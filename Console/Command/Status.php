<?php
/**
 * bin/magento sitefailurealerts:status — what each check reads, without sending anything.
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Console\Command;

use AgencyResourceKeeper\SiteFailureAlerts\Model\Readings;
use AgencyResourceKeeper\SiteFailureAlerts\Model\Rules;
use AgencyResourceKeeper\SiteFailureAlerts\Model\Watch;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Status extends Command
{
    public function __construct(private Watch $watch, private Readings $readings)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('sitefailurealerts:status')
            ->setDescription('Show what the silent failure checks read, without sending anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $settings = $this->watch->settings();
        $st = $this->watch->lastState();
        $r = $this->readings->collect($settings, empty($settings['enabled']['home']) ? '' : $this->watch->homeUrl(), time());
        $ev = Rules::evaluate($r, $settings, (array) ($st['memory'] ?? []));
        foreach ($r as $k => $v) {
            $output->writeln(str_pad($k, 10) . ' ' . ($v === null ? 'not measured here' : json_encode($v)));
        }
        foreach ($ev['problems'] as $k => $p) {
            $output->writeln('<comment>• ' . (Watch::LABELS[$k] ?? $k) . '</comment> — ' . $p['text']);
        }
        $output->writeln('Alerts go to: ' . (implode(', ', $this->watch->recipients()) ?: 'the log only'));
        $output->writeln('Last run: ' . (isset($st['last_run']) ? date('Y-m-d H:i:s', (int) $st['last_run']) . ' (' . ($st['last_from'] ?? '?') . ')' : 'never'));

        return Command::SUCCESS;
    }
}
