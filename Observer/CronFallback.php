<?php
/**
 * If Magento cron itself stops, nothing run by cron can notice. So, at most once every
 * 15 minutes, an ordinary storefront request looks at when cron last ran and, only when cron has
 * gone quiet, runs the checks at the end of the request, after the response has been sent.
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Observer;

use AgencyResourceKeeper\SiteFailureAlerts\Model\Readings;
use AgencyResourceKeeper\SiteFailureAlerts\Model\Watch;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class CronFallback implements ObserverInterface
{
    private const EVERY = 900;

    public function __construct(
        private Watch $watch,
        private Readings $readings,
        private DirectoryList $dirs,
        private LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $marker = $this->dirs->getPath(DirectoryList::VAR_DIR) . '/site_failure_alerts.look';
            $now = time();
            if (is_file($marker) && filemtime($marker) > $now - self::EVERY) {
                return;
            }
            @touch($marker, $now);
            if (!$this->watch->enabled()) {
                return;
            }
            $settings = $this->watch->settings();
            if (empty($settings['enabled']['cron'])) {
                return;
            }
            $cron = $this->readings->cron($now);
            if ($cron !== null && $cron['last_age_min'] !== null && $cron['last_age_min'] < $settings['cron_minutes']) {
                return; // cron is alive and runs the checks itself
            }
            // Run once the response has been sent. A storefront request does not open the home page itself.
            register_shutdown_function(function () use ($now): void {
                try {
                    if (function_exists('fastcgi_finish_request')) {
                        @fastcgi_finish_request();
                    }
                    $this->watch->run('web', $now, ['home']);
                } catch (\Throwable $e) {
                    $this->logger->error('[Site Failure Alerts] cron fallback failed: ' . $e->getMessage());
                }
            });
        } catch (\Throwable $e) {
            $this->logger->error('[Site Failure Alerts] cron fallback failed: ' . $e->getMessage());
        }
    }
}
