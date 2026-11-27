<?php

namespace GlpiPlugin\Azurecost\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Azurecost\Importer;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** php bin/console plugins:azurecost:import /path/to/consumo.db [--with-settings] */
class ImportCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:azurecost:import')
            ->setDescription('Imports the SQLite database of the stand-alone azure-consumo collector (replaces the collected data)')
            ->addArgument('file', InputArgument::REQUIRED, 'SQLite file (consumo.db)')
            ->addOption('with-settings', null, InputOption::VALUE_NONE, 'Also replace budgets and commitments already present in the plugin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $done = Importer::fromSqlite((string) $input->getArgument('file'), (bool) $input->getOption('with-settings'));
        } catch (\Throwable $e) {
            $output->writeln('<error>Import failed: ' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }
        foreach ($done as $table => $rows) {
            $output->writeln(sprintf('%-45s %d', $table, $rows));
        }
        $output->writeln('<info>Import finished.</info>');
        return self::SUCCESS;
    }
}
