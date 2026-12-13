<?php
/**
 * Site Failure Alerts — the rules: plain thresholds the store owner sets.
 * No learning, no scoring. Pure PHP, proven without Magento: tests/rules_test.php.
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Model;

final class Rules
{
    public const CHECKS = ['cron', 'orders', 'stuck', 'pending_payment', 'emails', 'indexers', 'home', 'admin'];

    public const MIN_ACTIVITY_30D = 3;

    public const BLANK_TEXT_CHARS = 50;

    public static function defaults(): array
    {
        return [
            'enabled' => array_fill_keys(self::CHECKS, true),
            'cron_minutes' => 30,
            'cron_errors_24h' => 10,
            'orders_hours' => 24,
            'stuck_days' => 3,
            'pending_payment_hours' => 6,
        ];
    }

    /** @param mixed $in */
    public static function normalise($in): array
    {
        $d = self::defaults();
        $in = is_array($in) ? $in : [];
        $out = $d;
        $en = isset($in['enabled']) && is_array($in['enabled']) ? $in['enabled'] : $d['enabled'];
        foreach (self::CHECKS as $c) {
            $out['enabled'][$c] = array_key_exists($c, $en) ? (bool) $en[$c] : true;
        }
        $out['cron_minutes'] = self::clamp($in['cron_minutes'] ?? $d['cron_minutes'], 5, 1440);
        $out['cron_errors_24h'] = self::clamp($in['cron_errors_24h'] ?? $d['cron_errors_24h'], 1, 100000);
        $out['orders_hours'] = self::clamp($in['orders_hours'] ?? $d['orders_hours'], 1, 720);
        $out['stuck_days'] = self::clamp($in['stuck_days'] ?? $d['stuck_days'], 1, 60);
        $out['pending_payment_hours'] = self::clamp($in['pending_payment_hours'] ?? $d['pending_payment_hours'], 1, 720);

        return $out;
    }

    /**
     * @return array{problems: array<string,array{text:string,event:bool}>, state: array<string,mixed>}
     */
    public static function evaluate(array $r, array $s, array $state): array
    {
        $on = $s['enabled'];
        $p = [];

        // 1. Magento cron: stopped, or failing a lot.
        $c = $r['cron'] ?? null;
        if (!empty($on['cron']) && is_array($c)) {
            if ($c['last_age_min'] === null) {
                $p['cron'] = self::problem('Magento cron has never run. Indexing, order e-mails, currency rates, sitemaps and clean-ups depend on it: add the crontab with "bin/magento cron:install".');
            } elseif ($c['last_age_min'] >= $s['cron_minutes']) {
                $p['cron'] = self::problem(sprintf('Magento cron last ran %d minutes ago. Indexing, order e-mails and clean-ups have stopped: check the server crontab ("bin/magento cron:run").', $c['last_age_min']));
            } elseif ($c['errors_24h'] >= $s['cron_errors_24h']) {
                $p['cron'] = self::problem(sprintf('%d cron jobs ended in error or were missed in the last 24 hours. See the cron_schedule table or var/log.', $c['errors_24h']));
            }
        }

        // 2. The store stopped taking orders.
        $o = $r['orders'] ?? null;
        if (!empty($on['orders']) && is_array($o) && $o['n_30d'] >= self::MIN_ACTIVITY_30D
            && $o['last_age_h'] !== null && $o['last_age_h'] >= $s['orders_hours']) {
            $p['orders'] = self::problem(sprintf('No new orders for %d hours. In the last 30 days this store took %d orders: check the checkout and the payment methods.', $o['last_age_h'], $o['n_30d']));
        }

        // 3. Paid orders left in "processing".
        if (!empty($on['stuck']) && is_array($o) && $o['stuck'] >= 1) {
            $p['stuck'] = self::problem(sprintf('%d paid %s been in "Processing" for more than %d days.', $o['stuck'], $o['stuck'] === 1 ? 'order has' : 'orders have', $s['stuck_days']));
        }

        // 4. Orders stuck waiting for the payment gateway's answer.
        if (!empty($on['pending_payment']) && is_array($o) && $o['pending_payment'] >= 1) {
            $p['pending_payment'] = self::problem(sprintf('%d %s been in "Pending Payment" for more than %d hours. The payment gateway\'s callback may not be reaching the store.', $o['pending_payment'], $o['pending_payment'] === 1 ? 'order has' : 'orders have', $s['pending_payment_hours']));
        }

        // 5. Order confirmation e-mails not sent.
        $e = $r['emails'] ?? null;
        if (!empty($on['emails']) && is_array($e) && $e['unsent'] >= 1) {
            $p['emails'] = self::problem(sprintf('%d order confirmation %s not been sent (older than one hour). Customers are not getting their confirmations: check the e-mail settings and cron.', $e['unsent'], $e['unsent'] === 1 ? 'e-mail has' : 'e-mails have'));
        }

        // 6. Indexers invalid: prices, stock and search go stale.
        $i = $r['indexers'] ?? null;
        if (!empty($on['indexers']) && is_array($i) && $i['invalid'] >= 1) {
            $p['indexers'] = self::problem(sprintf('%d %s need a reindex (%s). Prices, stock or search results on the store may be out of date.', $i['invalid'], $i['invalid'] === 1 ? 'indexer' : 'indexers', implode(', ', $i['names'])));
        }

        // 7. The home page.
        $h = $r['home'] ?? null;
        if (!empty($on['home']) && is_array($h)) {
            if ($h['error'] !== '') {
                $p['home'] = self::problem(sprintf('The store home page did not answer (%s).', $h['error']));
            } elseif ($h['code'] !== 200) {
                $p['home'] = self::problem(sprintf('The store home page answered with error %d.', $h['code']));
            } elseif ($h['text_n'] < self::BLANK_TEXT_CHARS) {
                $p['home'] = self::problem('The store home page opens but shows almost nothing (a blank page).');
            }
        }

        // 8. A new admin user. An event, told once.
        $a = $r['admins'] ?? null;
        $prev = isset($state['admins_n']) ? (int) $state['admins_n'] : null;
        if (is_array($a)) {
            if (!empty($on['admin']) && $prev !== null && $a['n'] > $prev) {
                $p['admin'] = self::problem(sprintf('A new admin user appeared: there are now %d active admin users (there were %d). If nobody on your team created it, treat it as a break-in.', $a['n'], $prev), true);
            }
            $state['admins_n'] = $a['n'];
        }

        return ['problems' => $p, 'state' => $state];
    }

    /**
     * @return array{new: array<string,string>, cleared: list<string>, open: array<string,int>}
     */
    public static function diff(array $problems, array $open, int $now): array
    {
        $new = [];
        $cleared = [];
        $next = [];
        foreach ($problems as $k => $pr) {
            if (!isset($open[$k])) {
                $new[$k] = $pr['text'];
            }
            if (!$pr['event']) {
                $next[$k] = isset($open[$k]) ? (int) $open[$k] : $now;
            }
        }
        foreach ($open as $k => $since) {
            if (!isset($problems[$k])) {
                $cleared[] = (string) $k;
            }
        }

        return ['new' => $new, 'cleared' => $cleared, 'open' => $next];
    }

    public static function visibleTextLength(string $html): int
    {
        $t = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $t = strip_tags($t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;

        return mb_strlen(trim($t));
    }

    private static function problem(string $text, bool $event = false): array
    {
        return ['text' => $text, 'event' => $event];
    }

    /** @param mixed $v */
    private static function clamp($v, int $lo, int $hi): int
    {
        $n = is_numeric($v) ? (int) $v : $lo;

        return max($lo, min($hi, $n));
    }
}
