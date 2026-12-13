<?php
/**
 * Site Failure Alerts — what the checks read. Counts and dates only: never a customer name,
 * address, amount or message. A reading the store cannot give is null ("not measured here").
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Model;

use Magento\Framework\App\ResourceConnection;

class Readings
{
    public function __construct(private ResourceConnection $resource)
    {
    }

    public function collect(array $settings, string $homeUrl, int $now): array
    {
        $on = $settings['enabled'];

        return [
            'cron' => !empty($on['cron']) ? $this->cron($now) : null,
            'orders' => (!empty($on['orders']) || !empty($on['stuck']) || !empty($on['pending_payment'])) ? $this->orders($settings, $now) : null,
            'emails' => !empty($on['emails']) ? $this->emails($now) : null,
            'indexers' => !empty($on['indexers']) ? $this->indexers() : null,
            'home' => !empty($on['home']) && $homeUrl !== '' ? $this->home($homeUrl) : null,
            'admins' => $this->admins(),
        ];
    }

    /** Magento writes these dates in UTC. */
    private static function at(int $ts): string
    {
        return gmdate('Y-m-d H:i:s', $ts);
    }

    private static function age(?string $date, int $now, int $unit): ?int
    {
        if (!$date) {
            return null;
        }
        $t = strtotime($date . ' UTC');

        return $t === false ? null : intdiv(max(0, $now - $t), $unit);
    }

    public function cron(int $now): ?array
    {
        try {
            $c = $this->resource->getConnection();
            $t = $this->resource->getTableName('cron_schedule');
            $last = $c->fetchOne($c->select()->from($t, ['MAX(executed_at)']));
            $errors = (int) $c->fetchOne($c->select()->from($t, ['COUNT(*)'])
                ->where('status IN (?)', ['error', 'missed'])
                ->where('scheduled_at >= ?', self::at($now - 86400)));

            return ['last_age_min' => self::age($last ?: null, $now, 60), 'errors_24h' => $errors];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function orders(array $s, int $now): ?array
    {
        try {
            $c = $this->resource->getConnection();
            $t = $this->resource->getTableName('sales_order');
            $row = $c->fetchRow($c->select()->from($t, ['n' => 'COUNT(*)', 'last' => 'MAX(created_at)'])
                ->where('created_at >= ?', self::at($now - 30 * 86400))
                ->where('state NOT IN (?)', ['canceled', 'pending_payment']));
            $stuck = (int) $c->fetchOne($c->select()->from($t, ['COUNT(*)'])
                ->where('state = ?', 'processing')
                ->where('created_at < ?', self::at($now - $s['stuck_days'] * 86400)));
            $pending = (int) $c->fetchOne($c->select()->from($t, ['COUNT(*)'])
                ->where('state = ?', 'pending_payment')
                ->where('created_at < ?', self::at($now - $s['pending_payment_hours'] * 3600))
                ->where('created_at >= ?', self::at($now - 7 * 86400)));

            return [
                'n_30d' => (int) $row['n'],
                'last_age_h' => self::age($row['last'] ?: null, $now, 3600),
                'stuck' => $stuck,
                'pending_payment' => $pending,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Orders flagged for a confirmation e-mail that never went out (older than one hour, last 7 days). */
    public function emails(int $now): ?array
    {
        try {
            $c = $this->resource->getConnection();
            $n = (int) $c->fetchOne($c->select()->from($this->resource->getTableName('sales_order'), ['COUNT(*)'])
                ->where('send_email = 1')
                ->where('email_sent IS NULL')
                ->where('created_at < ?', self::at($now - 3600))
                ->where('created_at >= ?', self::at($now - 7 * 86400)));

            return ['unsent' => $n];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function indexers(): ?array
    {
        try {
            $c = $this->resource->getConnection();
            $names = $c->fetchCol($c->select()->from($this->resource->getTableName('indexer_state'), ['indexer_id'])->where('status = ?', 'invalid'));

            return ['invalid' => count($names), 'names' => array_slice(array_map('strval', $names), 0, 5)];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function admins(): ?array
    {
        try {
            $c = $this->resource->getConnection();

            return ['n' => (int) $c->fetchOne($c->select()->from($this->resource->getTableName('admin_user'), ['COUNT(*)'])->where('is_active = 1'))];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function home(string $url): array
    {
        $out = ['code' => 0, 'text_n' => 0, 'error' => ''];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'Site Failure Alerts (self-check)',
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $out['error'] = self::short(curl_error($ch));
        } else {
            $out['code'] = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $out['text_n'] = Rules::visibleTextLength((string) $body);
        }
        curl_close($ch);

        return $out;
    }

    public static function short(string $m): string
    {
        $m = (string) preg_replace('/\s+/', ' ', $m);
        $m = (string) preg_replace('/\s*\(see https?:[^)]*\).*$/', '', $m);

        return mb_substr(trim($m), 0, 160);
    }
}
