<?php

namespace App\MessageHandler;

use App\Message\ProcessEdiConnection;
use App\Repository\EdiConnectionRepository;
use App\Service\EdiTransferService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ProcessEdiConnectionHandler
{
    public function __construct(
        private readonly EdiConnectionRepository $connections,
        private readonly EdiTransferService $transfer,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $ediLogger,
    ) {
    }

    public function __invoke(ProcessEdiConnection $message): void
    {
        $connection = $this->connections->find($message->connectionId);
        if (null === $connection) {
            return;
        }

        // Pro Verbindung darf nur ein Lauf gleichzeitig aktiv sein (auch bei mehreren Workern)
        $lock = $this->lockFactory->createLock('edi-connection-'.$connection->getId(), 3600);
        if (!$lock->acquire()) {
            $this->ediLogger->info(sprintf('[%s] Läuft bereits – übersprungen.', $connection->getName()));

            return;
        }

        try {
            // Doppelt eingereihte Nachrichten werden so zu No-ops
            if (!$message->force && !$connection->isDue(new \DateTimeImmutable())) {
                return;
            }
            $this->transfer->process($connection);
        } finally {
            $lock->release();
        }
    }
}
