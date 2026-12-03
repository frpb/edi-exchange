<?php

namespace App\Entity;

use App\Enum\Direction;
use App\Enum\TransferStatus;
use App\Repository\TransferLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/*
 * Indizes für lange Aufbewahrung (Jahre, Millionen Zeilen). Alle enden auf created_at, damit
 * "neueste zuerst" direkt aus dem Index gelesen wird (InnoDB hängt die id implizit an):
 *  - idx_log_created:            Gesamtprotokoll, Dashboard, Löschen alter Einträge
 *  - idx_log_connection_created: Detailseite / Filter nach Verbindung (dient auch dem Fremdschlüssel)
 *  - idx_log_status_created:     Filter "nur Fehler", Fehlerzähler im Dashboard
 *  - idx_log_direction_created:  Filter nach Richtung, Dateizähler im Dashboard
 */
#[ORM\Entity(repositoryClass: TransferLogRepository::class)]
#[ORM\Index(name: 'idx_log_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_log_connection_created', columns: ['connection_id', 'created_at'])]
#[ORM\Index(name: 'idx_log_status_created', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'idx_log_direction_created', columns: ['direction', 'created_at'])]
class TransferLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private EdiConnection $connection;

    #[ORM\Column(length: 20, enumType: Direction::class, nullable: true)]
    private ?Direction $direction;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fileName;

    #[ORM\Column(nullable: true)]
    private ?int $fileSize;

    #[ORM\Column(length: 20, enumType: TransferStatus::class)]
    private TransferStatus $status;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $message;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(EdiConnection $connection, TransferStatus $status, ?Direction $direction = null, ?string $fileName = null, ?int $fileSize = null, ?string $message = null)
    {
        $this->connection = $connection;
        $this->status = $status;
        $this->direction = $direction;
        $this->fileName = $fileName;
        $this->fileSize = $fileSize;
        $this->message = $message;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getConnection(): EdiConnection { return $this->connection; }
    public function getDirection(): ?Direction { return $this->direction; }
    public function getFileName(): ?string { return $this->fileName; }
    public function getFileSize(): ?int { return $this->fileSize; }
    public function getStatus(): TransferStatus { return $this->status; }
    public function getMessage(): ?string { return $this->message; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
