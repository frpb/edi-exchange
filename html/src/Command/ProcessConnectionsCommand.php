<?php

namespace App\Command;

use App\Repository\EdiConnectionRepository;
use App\Service\EdiTransferService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:edi:process', description: 'Verarbeitet EDI-Verbindungen sofort (synchron, ohne Messenger).')]
final class ProcessConnectionsCommand extends Command
{
    public function __construct(
        private readonly EdiConnectionRepository $connections,
        private readonly EdiTransferService $transfer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'ID der Verbindung (leer = alle aktiven)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = $input->getArgument('id');
        $list = null !== $id ? array_filter([$this->connections->find((int) $id)]) : $this->connections->findActive();

        if ([] === $list) {
            $io->warning('Keine Verbindung gefunden.');

            return Command::FAILURE;
        }

        $ok = true;
        foreach ($list as $connection) {
            $result = $this->transfer->process($connection);
            $ok = $ok && $result->isSuccess();
            $result->isSuccess()
                ? $io->success(sprintf('%s: %s', $connection->getName(), $result->summary()))
                : $io->error(sprintf('%s: %s', $connection->getName(), $result->summary()));
        }

        return $ok ? Command::SUCCESS : Command::FAILURE;
    }
}
