<?php

namespace GlpiPlugin\Azurecost\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Azurecost\Focus;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** php bin/console plugins:azurecost:import-focus /path/to/focus.csv[.gz] [more files] */
class ImportFocusCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:azurecost:import-focus')
            ->setDescription('Imports FOCUS cost files (AWS, Google Cloud, ...); replaces, per account, the months they contain')
            ->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'CSV or CSV.GZ files')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read the files and show what would be imported, writing nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $files = [];
        foreach ((array) $input->getArgument('files') as $path) {
            $files[$path] = basename($path);
        }
        try {
            $done = Focus::import($files, (bool) $input->getOption('dry-run'));
        } catch (\Throwable $e) {
            $output->writeln('<error>Import failed: ' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }
        foreach (Focus::describe($done) as $line) {
            $output->writeln($line);
        }
        $output->writeln($input->getOption('dry-run') ? '<info>Dry run: nothing was written.</info>' : '<info>Import finished.</info>');
        return self::SUCCESS;
    }
}
