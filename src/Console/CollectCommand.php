<?php

namespace GlpiPlugin\Azurecost\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Azurecost\Collector;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * php bin/console plugins:azurecost:collect [--full] [--budget=120] [--until-done] [--max-minutes=60]
 * Runs the collector by hand (the automatic action "Collect" does the same on schedule).
 */
class CollectCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:azurecost:collect')
            ->setDescription('Collects Azure cost data now (resumes a collection in progress)')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Start a full collection (whole history)')
            ->addOption('budget', null, InputOption::VALUE_REQUIRED, 'Seconds of work per pass', '120')
            ->addOption('until-done', null, InputOption::VALUE_NONE, 'Keep running passes until the collection ends')
            ->addOption('max-minutes', null, InputOption::VALUE_REQUIRED, 'Time limit for --until-done', '60');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!Collector::configured()) {
            $output->writeln('<error>The Azure connection is not configured (tenant, client id and secret).</error>');
            return self::FAILURE;
        }
        if (Collector::state() === null) {
            Collector::request((bool) $input->getOption('full'));
        }
        $budget = max(10, (int) $input->getOption('budget'));
        $limit = time() + 60 * max(1, (int) $input->getOption('max-minutes'));
        do {
            $result = (new Collector())->run($budget);
            $progress = Collector::progress();
            $output->writeln(sprintf(
                '%s  %s: %d step(s), %d row(s)%s',
                gmdate('H:i:s'),
                $result['status'],
                $result['steps'],
                $result['rows'],
                $progress ? " — {$progress['done']}/{$progress['total']}" : ''
            ));
        } while ($input->getOption('until-done') && $result['status'] === 'running' && time() < $limit);

        return in_array($result['status'], ['ok', 'partial', 'running', 'idle'], true) ? self::SUCCESS : self::FAILURE;
    }
}
