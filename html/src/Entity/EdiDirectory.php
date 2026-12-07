<?php

namespace App\Entity;

use App\Enum\Direction;
use App\Enum\RemoteAfterDownload;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ein Verzeichnispaar (remote <-> lokal) einer EDI-Verbindung.
 * Das lokale Verzeichnis liegt immer unterhalb des Root-Verzeichnisses der Verbindung.
 */
#[ORM\Entity]
class EdiDirectory
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'directories')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?EdiConnection $connection = null;

    #[ORM\Column(length: 20, enumType: Direction::class)]
    private Direction $direction = Direction::Inbound;

    /**
     * Pfad auf dem SFTP-Server relativ zum Remote-Root der Verbindung, z. B. "out" oder "partner/inbox".
     * Leer = direkt das Remote-Root-Verzeichnis.
     */
    #[ORM\Column(length: 255)]
    #[Assert\Length(max: 255)]
    #[Assert\Regex('#(^|/)\.\.(/|$)#', match: false, message: '".." ist im Remote-Pfad nicht erlaubt.')]
    #[Assert\Regex('#^/#', match: false, message: 'Der Remote-Pfad muss relativ zum Remote-Root-Verzeichnis sein.')]
    private string $remotePath = '';

    /** Pfad relativ zum Root-Verzeichnis der Verbindung, z. B. "in" oder "out/orders" */
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Regex('#^[A-Za-z0-9._\-/]+$#', message: 'Nur Buchstaben, Ziffern, Punkt, Unterstrich, Bindestrich und / erlaubt.')]
    #[Assert\Regex('#(^|/)\.\.(/|$)#', match: false, message: '".." ist im lokalen Pfad nicht erlaubt.')]
    #[Assert\Regex('#^/#', match: false, message: 'Der lokale Pfad muss relativ zum Root-Verzeichnis sein.')]
    private string $localPath = '';

    /** Dateimuster (fnmatch), z. B. "*" oder "*.edi" */
    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    private string $filePattern = '*';

    /** Nur für eingehende Verzeichnisse relevant */
    #[ORM\Column(length: 20, enumType: RemoteAfterDownload::class)]
    private RemoteAfterDownload $remoteAfterDownload = RemoteAfterDownload::Delete;

    /** Nur für ausgehende Verzeichnisse: erst als .part hochladen und danach umbenennen */
    #[ORM\Column]
    private bool $uploadWithTempName = true;

    /**
     * Vorhandene Dateien im Zielverzeichnis überschreiben (eingehend: lokal, ausgehend: auf dem Server).
     * Aus: Datei wird übersprungen und bleibt an der Quelle liegen; beim nächsten Lauf erneuter Versuch.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $overwriteExisting = true;

    /** Reihenfolge der Übertragung innerhalb der Verbindung: kleinere Zahl = früher (1 vor 10). */
    #[ORM\Column(options: ['default' => 10])]
    #[Assert\NotNull]
    #[Assert\Range(min: 0, max: 9999)]
    private int $priority = 10;

    public function getId(): ?int { return $this->id; }

    public function getConnection(): ?EdiConnection { return $this->connection; }
    public function setConnection(?EdiConnection $connection): static { $this->connection = $connection; return $this; }

    public function getDirection(): Direction { return $this->direction; }
    public function setDirection(Direction $direction): static { $this->direction = $direction; return $this; }

    public function getRemotePath(): string { return $this->remotePath; }
    public function setRemotePath(?string $v): static
    {
        $v = rtrim(trim((string) $v), '/');
        // "/" allein oder "." bedeutet: direkt das Remote-Root-Verzeichnis
        $this->remotePath = '.' === $v ? '' : $v;

        return $this;
    }

    /** Vollständiger Pfad auf dem Server: Remote-Root der Verbindung + relativer Remote-Pfad. */
    public function getFullRemotePath(): string
    {
        $root = $this->connection?->getRemoteRootDirectory() ?? '/';
        if ('' === $this->remotePath) {
            return $root;
        }

        return ('/' === $root ? '' : $root).'/'.$this->remotePath;
    }

    public function getLocalPath(): string { return $this->localPath; }
    public function setLocalPath(?string $v): static { $this->localPath = trim(trim((string) $v), '/'); return $this; }

    public function getFilePattern(): string { return $this->filePattern; }
    public function setFilePattern(?string $v): static { $v = trim((string) $v); $this->filePattern = '' === $v ? '*' : $v; return $this; }

    public function getRemoteAfterDownload(): RemoteAfterDownload { return $this->remoteAfterDownload; }
    public function setRemoteAfterDownload(RemoteAfterDownload $v): static { $this->remoteAfterDownload = $v; return $this; }

    public function isUploadWithTempName(): bool { return $this->uploadWithTempName; }
    public function setUploadWithTempName(bool $v): static { $this->uploadWithTempName = $v; return $this; }

    public function isOverwriteExisting(): bool { return $this->overwriteExisting; }
    public function setOverwriteExisting(bool $v): static { $this->overwriteExisting = $v; return $this; }

    public function getPriority(): int { return $this->priority; }
    public function setPriority(?int $v): static { $this->priority = $v ?? 10; return $this; }
}
