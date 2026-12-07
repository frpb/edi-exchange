<?php

namespace App\MessageHandler;

use App\Message\PurgeTransferLogs;
use App\Repository\TransferLogRepository;
use App\Service\SaveArchiver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PurgeTransferLogsHandler
{
    public function __construct(
        private readonly TransferLogRepository $logs,
        private readonly SaveArchiver $archiver,
        #[Autowire('%env(int:EDI_LOG_RETENTION_DAYS)%')] private readonly int $retentionDays,
    ) {
    }

    public function __invoke(PurgeTransferLogs $message): void
    {
        if ($this->retentionDays <= 0) {
            return;
        }
        $before = new \DateTimeImmutable(sprintf('-%d days', $this->retentionDays));

        // Ist die Archivierung an, nur löschen, was schon in einem Archiv steckt
        if ($this->archiver->getDays() > 0) {
            $archivedUntil = $this->archiver->getLogsArchivedUntil();
            if (null === $archivedUntil) {
                return;   // noch nie archiviert -> nichts löschen
            }
            $before = min($before, $archivedUntil);
        }
        $this->logs->purgeOlderThan($before);
    }
}
