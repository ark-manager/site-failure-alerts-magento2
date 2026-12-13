<?php
/**
 * bin/magento module:uninstall removes what the module kept: its state flag and its settings.
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

class Uninstall implements UninstallInterface
{
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $c = $setup->getConnection();
        $c->delete($setup->getTable('flag'), ['flag_code = ?' => 'site_failure_alerts_state']);
        $c->delete($setup->getTable('core_config_data'), ['path LIKE ?' => 'site_failure_alerts/%']);
    }
}
