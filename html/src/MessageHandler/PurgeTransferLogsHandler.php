<?php

namespace App\MessageHandler;

use App\Message\PurgeTransferLogs;
use App\Repository\TransferLogRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PurgeTransferLogsHandler
{
    public function __construct(
        private readonly TransferLogRepository $logs,
        #[Autowire('%env(int:EDI_LOG_RETENTION_DAYS)%')] private readonly int $retentionDays,
    ) {
    }

    public function __invoke(PurgeTransferLogs $message): void
    {
        if ($this->retentionDays > 0) {
            $this->logs->purgeOlderThan(new \DateTimeImmutable(sprintf('-%d days', $this->retentionDays)));
        }
    }
}
