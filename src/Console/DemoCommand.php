<?php

namespace GlpiPlugin\Azurecost\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Azurecost\Db;
use GlpiPlugin\Azurecost\Demo;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** php bin/console plugins:azurecost:demo [--months=14] [--currency=USD] [--force] */
class DemoCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:azurecost:demo')
            ->setDescription('Loads fictitious cost data to evaluate the panel (replaces the collected data)')
            ->addOption('months', null, InputOption::VALUE_REQUIRED, 'Months of history', '14')
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, 'ISO 4217 currency code', 'USD')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Replace existing non-demo data');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $real = (int) Db::value('SELECT COUNT(*) FROM `' . Db::COLLECTIONS . "` WHERE `mode` <> 'demo'");
        if ($real > 0 && !$input->getOption('force')) {
            $output->writeln('<error>There is collected (non-demo) data. Use --force to replace it.</error>');
            return self::FAILURE;
        }
        $currency = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) $input->getOption('currency')), 0, 3)) ?: 'USD';
        $n = Demo::load(max(1, min(60, (int) $input->getOption('months'))), $currency);
        $output->writeln("<info>Demo data loaded: {$n} cost rows ({$currency}).</info>");
        return self::SUCCESS;
    }
}
