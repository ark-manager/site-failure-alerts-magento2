<?php
/**
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Cron;

use AgencyResourceKeeper\SiteFailureAlerts\Model\Watch;

class Check
{
    public function __construct(private Watch $watch)
    {
    }

    public function execute(): void
    {
        if ($this->watch->enabled()) {
            $this->watch->run('cron');
        }
    }
}
