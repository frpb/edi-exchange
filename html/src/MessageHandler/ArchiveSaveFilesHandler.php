<?php

namespace App\MessageHandler;

use App\Message\ArchiveSaveFiles;
use App\Service\SaveArchiver;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Wird täglich vom Scheduler angestoßen, archiviert aber nur einmal pro Kalendermonat
 * (beim ersten erfolgreichen Lauf im Monat). So wird ein Monat auch dann nicht übersprungen,
 * wenn der Server am 1. nicht lief oder die Archivierung fehlschlug (z. B. Speicher voll):
 * dann wird es täglich erneut versucht, bis es klappt.
 */
#[AsMessageHandler]
final class ArchiveSaveFilesHandler
{
    public function __construct(private readonly SaveArchiver $archiver)
    {
    }

    public function __invoke(ArchiveSaveFiles $message): void
    {
        $now = new \DateTimeImmutable();
        if (!$this->archiver->isDueThisMonth($now)) {
            return;
        }
        try {
            $this->archiver->archive(null, $now);
        } catch (\Throwable) {
            // Fehler steht bereits im Protokoll (SaveArchiver::logFailure). Den Lauf NICHT als erledigt
            // markieren, damit der Scheduler es am nächsten Tag automatisch erneut versucht.
            return;
        }
        try {
            $this->archiver->markRun($now);
        } catch (\Throwable) {
            // Markierung nicht schreibbar: dann läuft es morgen eben noch einmal (findet nichts Neues)
        }
    }
}
