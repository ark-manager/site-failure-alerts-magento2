<?php
/**
 * Open problems in the admin's system messages — if e-mail is what broke, an e-mail cannot tell you.
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Model;

use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;

class SystemMessage implements MessageInterface
{
    public function __construct(private Watch $watch, private Escaper $escaper)
    {
    }

    public function getIdentity(): string
    {
        // Stable while the same problems stay open (their text changes as minutes pass).
        $keys = array_keys($this->texts());
        sort($keys);

        return 'site_failure_alerts_' . md5(implode(',', $keys));
    }

    public function isDisplayed(): bool
    {
        return $this->texts() !== [];
    }

    public function getText(): string
    {
        $items = [];
        foreach ($this->texts() as $k => $t) {
            $items[] = '<li>' . $this->escaper->escapeHtml((Watch::LABELS[$k] ?? $k) . ' — ' . $t) . '</li>';
        }

        return '<strong>Site Failure Alerts</strong><ul>' . implode('', $items) . '</ul>';
    }

    public function getSeverity(): int
    {
        return self::SEVERITY_MAJOR;
    }

    private function texts(): array
    {
        return (array) ($this->watch->lastState()['texts'] ?? []);
    }
}
