<?php
/**
 * bin/magento sitefailurealerts:check
 *
 * @copyright 2026 Agency Resource Keeper
 * @license   OSL-3.0
 */
declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Console\Command;

use AgencyResourceKeeper\SiteFailureAlerts\Model\Watch;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command
{
    public function __construct(private Watch $watch)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('sitefailurealerts:check')
            ->setDescription('Run the silent failure checks now and send an alert if something changed')
            ->addOption('test-mail', null, InputOption::VALUE_NONE, 'Send a test alert instead');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('test-mail')) {
            $ok = $this->watch->send('Site Failure Alerts test', 'This is a test. When a silent failure is found, the alert will arrive like this one.');
            $output->writeln($ok ? 'Test e-mail sent to ' . implode(', ', $this->watch->recipients()) : '<error>The test e-mail could not be sent: see var/log.</error>');

            return $ok ? Command::SUCCESS : Command::FAILURE;
        }
        $r = $this->watch->run('command');
        if (empty($r['ran'])) {
            $output->writeln('Another check is running right now.');

            return Command::SUCCESS;
        }
        foreach ($r['problems'] as $k => $t) {
            $output->writeln('<comment>• ' . (Watch::LABELS[$k] ?? $k) . '</comment> — ' . $t);
        }
        foreach ($r['cleared'] as $k) {
            $output->writeln('<info>✓ ' . (Watch::LABELS[$k] ?? $k) . '</info> — back to normal.');
        }
        if (!$r['problems']) {
            $output->writeln('No silent failures found.');
        }

        return Command::SUCCESS;
    }
}
