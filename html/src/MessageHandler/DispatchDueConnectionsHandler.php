<?php

namespace App\MessageHandler;

use App\Message\DispatchDueConnections;
use App\Message\ProcessEdiConnection;
use App\Repository\EdiConnectionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final class DispatchDueConnectionsHandler
{
    public function __construct(
        private readonly EdiConnectionRepository $connections,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function __invoke(DispatchDueConnections $message): void
    {
        $now = new \DateTimeImmutable();
        foreach ($this->connections->findActive() as $connection) {
            if ($connection->isDue($now)) {
                $this->bus->dispatch(new ProcessEdiConnection($connection->getId()));
            }
        }
    }
}
