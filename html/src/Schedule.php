<?php

namespace App;

use App\Message\ArchiveSaveFiles;
use App\Message\DispatchDueConnections;
use App\Message\PurgeTransferLogs;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Schedule "default" -> Transport "scheduler_default".
 * Gestartet wird er über: bin/console messenger:consume scheduler_default
 *
 * Jede Minute wird geprüft, welche Verbindungen laut ihrem Intervall fällig sind.
 * Die eigentliche Übertragung läuft dann asynchron im Worker (Transport "async").
 */
#[AsSchedule]
class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(RecurringMessage::every('1 minute', new DispatchDueConnections()))
            ->add(RecurringMessage::every('1 day', new PurgeTransferLogs(), from: new \DateTimeImmutable('03:00')))
            // save-Ordner archivieren: täglich geprüft, ausgeführt wird nur beim ersten Lauf im Monat.
            // Läuft bewusst im Scheduler-Prozess (nicht im Worker), damit laufende Übertragungen nicht warten müssen.
            ->add(RecurringMessage::every('1 day', new ArchiveSaveFiles(), from: new \DateTimeImmutable('02:30')))
        ;
    }
}
