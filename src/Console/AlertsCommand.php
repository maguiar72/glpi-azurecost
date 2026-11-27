<?php

namespace GlpiPlugin\Azurecost\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Azurecost\Alert;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** php bin/console plugins:azurecost:alerts — evaluates the alerts now (done automatically after each collection). */
class AlertsCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:azurecost:alerts')
            ->setDescription('Evaluates budget, commitment and collection alerts now and sends the notifications');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $r = Alert::evaluate();
        $output->writeln(sprintf('new: %d, repeated: %d, closed: %d, active: %d', $r['new'], $r['repeated'], $r['closed'], $r['active']));
        foreach (Alert::active() as $a) {
            $output->writeln(' - ' . $a['name'] . ': ' . $a['message']);
        }
        return self::SUCCESS;
    }
}
