<?php
/**
 * Site Failure Alerts — one run: read, compare with the owner's thresholds, tell what changed.
 * An open problem is never told twice.
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State as AppState;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Watch
{
    public const LABELS = [
        'cron' => 'Cron',
        'orders' => 'Orders',
        'stuck' => 'Processing orders',
        'pending_payment' => 'Pending payments',
        'emails' => 'Order e-mails',
        'indexers' => 'Indexers',
        'home' => 'Home page',
        'admin' => 'Admin users',
    ];

    private const FLAG = 'site_failure_alerts_state';
    private const P = 'site_failure_alerts/general/';

    public function __construct(
        private Readings $readings,
        private ScopeConfigInterface $config,
        private FlagManager $flags,
        private LockManagerInterface $locks,
        private TransportBuilder $transportBuilder,
        private StoreManagerInterface $storeManager,
        private LoggerInterface $logger,
        private AppState $appState
    ) {
    }

    public function enabled(): bool
    {
        return (bool) $this->config->getValue(self::P . 'enabled');
    }

    public function settings(): array
    {
        $enabled = [];
        foreach (Rules::CHECKS as $c) {
            $v = $this->config->getValue(self::P . 'check_' . $c);
            $enabled[$c] = $v === null ? true : (bool) $v;
        }

        return Rules::normalise([
            'enabled' => $enabled,
            'cron_minutes' => $this->config->getValue(self::P . 'cron_minutes'),
            'cron_errors_24h' => $this->config->getValue(self::P . 'cron_errors_24h'),
            'orders_hours' => $this->config->getValue(self::P . 'orders_hours'),
            'stuck_days' => $this->config->getValue(self::P . 'stuck_days'),
            'pending_payment_hours' => $this->config->getValue(self::P . 'pending_payment_hours'),
        ]);
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $raw = (string) $this->config->getValue(self::P . 'recipients');
        if (trim($raw) === '') {
            $raw = (string) $this->config->getValue('trans_email/ident_general/email');
        }
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $a) {
            if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) {
                $out[] = $a;
            }
        }

        return array_values(array_unique($out));
    }

    public function homeUrl(): string
    {
        $u = trim((string) $this->config->getValue(self::P . 'home_url'));
        if ($u !== '') {
            return preg_match('#^https?://#i', $u) ? $u : '';
        }
        try {
            return (string) $this->storeManager->getDefaultStoreView()->getBaseUrl();
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function lastState(): array
    {
        $s = $this->flags->getFlagData(self::FLAG);

        return is_array($s) ? $s : [];
    }

    /**
     * @param list<string> $skip Checks not run this time (they keep what the last run found).
     */
    public function run(string $source, ?int $now = null, array $skip = []): array
    {
        $now ??= time();
        if (!$this->locks->lock('site_failure_alerts', 0)) {
            return ['ran' => false];
        }
        try {
            $st = $this->lastState();
            $settings = $this->settings();
            foreach ($skip as $k) {
                $settings['enabled'][$k] = false;
            }
            $readings = $this->readings->collect($settings, empty($settings['enabled']['home']) ? '' : $this->homeUrl(), $now);
            $ev = Rules::evaluate($readings, $settings, (array) ($st['memory'] ?? []));
            $problems = $ev['problems'];
            $texts = (array) ($st['texts'] ?? []);
            foreach ($skip as $k) {
                if (isset($st['open'][$k], $texts[$k])) {
                    $problems[$k] = ['text' => (string) $texts[$k], 'event' => false];
                }
            }
            $open = (array) ($st['open'] ?? []);
            $d = Rules::diff($problems, $open, $now);
            $sent = false;
            if ($d['new'] || $d['cleared']) {
                $sent = $this->tell($d['new'], $d['cleared'], $problems);
                if (!$sent) {
                    $d['open'] = $open;
                }
            }
            $keep = [];
            foreach ($problems as $k => $p) {
                if (!$p['event']) {
                    $keep[$k] = $p['text'];
                }
            }
            $this->flags->saveFlag(self::FLAG, [
                'open' => $d['open'],
                'texts' => $keep,
                'memory' => ($sent || (!$d['new'] && !$d['cleared'])) ? $ev['state'] : (array) ($st['memory'] ?? []),
                'last_run' => $now,
                'last_from' => $source,
            ]);

            return [
                'ran' => true,
                'problems' => array_map(static fn ($p) => $p['text'], $problems),
                'new' => $d['new'],
                'cleared' => $d['cleared'],
                'sent' => $sent,
                'readings' => $readings,
            ];
        } finally {
            $this->locks->unlock('site_failure_alerts');
        }
    }

    private function tell(array $new, array $cleared, array $all): bool
    {
        $lines = [];
        foreach ($new as $k => $t) {
            $this->logger->warning('[Site Failure Alerts] ' . (self::LABELS[$k] ?? $k) . ': ' . $t);
            $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $t;
        }
        foreach ($cleared as $k) {
            $this->logger->info('[Site Failure Alerts] ' . (self::LABELS[$k] ?? $k) . ': back to normal.');
            $lines[] = '✓ ' . (self::LABELS[$k] ?? $k) . ' — back to normal.';
        }
        $still = array_diff_key($all, $new);
        if ($still) {
            $lines[] = '';
            $lines[] = 'Still open:';
            foreach ($still as $k => $p) {
                $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $p['text'];
            }
        }
        $store = (string) ($this->config->getValue('general/store_information/name') ?: parse_url($this->homeUrl(), PHP_URL_HOST) ?: 'Magento');
        $subject = $new
            ? sprintf('[%s] %d silent %s found', $store, count($new), count($new) === 1 ? 'failure' : 'failures')
            : sprintf('[%s] back to normal', $store);

        return $this->send($subject, implode("\n", $lines));
    }

    public function send(string $subject, string $body): bool
    {
        $to = $this->recipients();
        if (!$to) {
            $this->logger->warning('[Site Failure Alerts] no recipients set: ' . $subject);

            return true;
        }
        $body .= "\n\n— Site Failure Alerts\n\n"
            . "Looking after many client stores? Agency Resource Keeper reads every site and server\n"
            . "against its own normal and gives your team one prioritised list: https://www.ark-manager.com/\n";
        try {
            // From bin/magento no area is set, and e-mail templates need one: emulate the storefront.
            $this->appState->emulateAreaCode(Area::AREA_FRONTEND, function () use ($subject, $body, $to): void {
                $this->transportBuilder
                    ->setTemplateIdentifier('site_failure_alerts_alert')
                    ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => Store::DEFAULT_STORE_ID])
                    ->setTemplateVars(['subject' => $subject, 'body' => $body])
                    ->setFromByScope('general')
                    ->addTo($to)
                    ->getTransport()
                    ->sendMessage();
            });

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('[Site Failure Alerts] could not send the alert: ' . $e->getMessage());

            return false;
        }
    }
}
