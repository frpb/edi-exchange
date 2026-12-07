<?php

namespace App\Entity;

use App\Enum\AuthType;
use App\Repository\EdiConnectionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: EdiConnectionRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity('name', message: 'Es gibt bereits eine Verbindung mit diesem Namen.')]
#[UniqueEntity('rootDirectory', message: 'Dieses Root-Verzeichnis wird bereits von einer anderen Verbindung verwendet.')]
class EdiConnection
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private string $name = '';

    #[ORM\Column]
    private bool $active = true;

    /** Debug-Protokoll: auch Läufe ohne Dateiübertragung im Protokoll eintragen */
    #[ORM\Column(options: ['default' => false])]
    private bool $debugLog = false;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $host = '';

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 65535)]
    private int $port = 22;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    private string $username = '';

    #[ORM\Column(length: 20, enumType: AuthType::class)]
    private AuthType $authType = AuthType::Password;

    /** Verschlüsselt (sodium secretbox), siehe SecretEncryptor */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $passwordEncrypted = null;

    /** Verschlüsselt (sodium secretbox), siehe SecretEncryptor */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $privateKeyEncrypted = null;

    /** Verschlüsselt (sodium secretbox), siehe SecretEncryptor */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $privateKeyPassphraseEncrypted = null;

    /**
     * SHA256-Fingerprint des Server-Host-Keys. Leer = wird beim ersten Verbindungsaufbau übernommen (TOFU).
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $hostKeyFingerprint = null;

    /**
     * Name des lokalen Root-Verzeichnisses dieser Verbindung (relativ zu EDI_DATA_DIR).
     */
    #[ORM\Column(length: 100, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Regex('/^[A-Za-z0-9._-]+$/', message: 'Nur Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich erlaubt.')]
    #[Assert\Regex('/^\.+$/', match: false, message: 'Ungültiger Verzeichnisname.')]
    private string $rootDirectory = '';

    /**
     * Root-Verzeichnis auf dem SFTP-Server. Alle Remote-Verzeichnisse der Verbindung liegen darunter.
     * Absolut (z. B. "/home/partner/edi") oder relativ zum Login-Verzeichnis (z. B. "edi").
     */
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Assert\Regex('#(^|/)\.\.(/|$)#', match: false, message: '".." ist im Remote-Root-Verzeichnis nicht erlaubt.')]
    private string $remoteRootDirectory = '/';

    /** Abrufintervall in Minuten */
    #[ORM\Column]
    #[Assert\Range(min: 1, max: 10080)]
    private int $intervalMinutes = 5;

    #[ORM\Column]
    #[Assert\Range(min: 5, max: 600)]
    private int $timeoutSeconds = 30;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRunAt = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $lastStatus = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $lastMessage = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, EdiDirectory> */
    #[ORM\OneToMany(targetEntity: EdiDirectory::class, mappedBy: 'connection', cascade: ['persist', 'remove'], orphanRemoval: true)]
    // Reihenfolge der Übertragungen: niedrigere Priorität zuerst, bei Gleichstand in Anlage-Reihenfolge.
    // Strings statt \SortDirection (das Enum gibt es erst ab PHP 8.6, das Image nutzt PHP 8.4).
    #[ORM\OrderBy(['priority' => 'ASC', 'id' => 'ASC'])]
    #[Assert\Valid]
    private Collection $directories;

    public function __construct()
    {
        $this->directories = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function isDue(\DateTimeImmutable $now): bool
    {
        if (!$this->active) {
            return false;
        }
        if (null === $this->lastRunAt) {
            return true;
        }

        // 10 Sekunden Toleranz, damit ein Lauf jede Minute nicht wegen Sekundenbruchteilen ausfällt
        return $this->lastRunAt->modify(sprintf('+%d minutes -10 seconds', $this->intervalMinutes)) <= $now;
    }

    public function getId(): ?int { return $this->id; }

    public function getName(): string { return $this->name; }
    public function setName(?string $name): static { $this->name = trim((string) $name); return $this; }

    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): static { $this->active = $active; return $this; }
    public function isDebugLog(): bool { return $this->debugLog; }
    public function setDebugLog(bool $debugLog): static { $this->debugLog = $debugLog; return $this; }

    public function getHost(): string { return $this->host; }
    public function setHost(?string $host): static { $this->host = trim((string) $host); return $this; }

    public function getPort(): int { return $this->port; }
    public function setPort(?int $port): static { $this->port = $port ?? 22; return $this; }

    public function getUsername(): string { return $this->username; }
    public function setUsername(?string $username): static { $this->username = trim((string) $username); return $this; }

    public function getAuthType(): AuthType { return $this->authType; }
    public function setAuthType(AuthType $authType): static { $this->authType = $authType; return $this; }

    public function getPasswordEncrypted(): ?string { return $this->passwordEncrypted; }
    public function setPasswordEncrypted(?string $v): static { $this->passwordEncrypted = $v; return $this; }

    public function getPrivateKeyEncrypted(): ?string { return $this->privateKeyEncrypted; }
    public function setPrivateKeyEncrypted(?string $v): static { $this->privateKeyEncrypted = $v; return $this; }

    public function getPrivateKeyPassphraseEncrypted(): ?string { return $this->privateKeyPassphraseEncrypted; }
    public function setPrivateKeyPassphraseEncrypted(?string $v): static { $this->privateKeyPassphraseEncrypted = $v; return $this; }

    public function getHostKeyFingerprint(): ?string { return $this->hostKeyFingerprint; }
    public function setHostKeyFingerprint(?string $v): static { $this->hostKeyFingerprint = ('' === trim((string) $v)) ? null : trim($v); return $this; }

    public function getRootDirectory(): string { return $this->rootDirectory; }
    public function setRootDirectory(?string $v): static { $this->rootDirectory = trim((string) $v); return $this; }

    public function getRemoteRootDirectory(): string { return $this->remoteRootDirectory; }
    public function setRemoteRootDirectory(?string $v): static
    {
        $v = trim((string) $v);
        $this->remoteRootDirectory = '/' === $v ? $v : rtrim($v, '/');

        return $this;
    }

    public function getIntervalMinutes(): int { return $this->intervalMinutes; }
    public function setIntervalMinutes(?int $v): static { $this->intervalMinutes = $v ?? 5; return $this; }

    public function getTimeoutSeconds(): int { return $this->timeoutSeconds; }
    public function setTimeoutSeconds(?int $v): static { $this->timeoutSeconds = $v ?? 30; return $this; }

    public function getLastRunAt(): ?\DateTimeImmutable { return $this->lastRunAt; }
    public function getLastStatus(): ?string { return $this->lastStatus; }
    public function getLastMessage(): ?string { return $this->lastMessage; }

    public function markRun(string $status, ?string $message, ?\DateTimeImmutable $at = null): static
    {
        $this->lastRunAt = $at ?? new \DateTimeImmutable();
        $this->lastStatus = $status;
        $this->lastMessage = $message;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** @return Collection<int, EdiDirectory> */
    /**
     * Neue, noch nicht gespeicherte Verbindung mit denselben Einstellungen und Verzeichnissen.
     * Laufzeitdaten (letzter Lauf, Status) werden nicht übernommen, die Kopie ist zunächst inaktiv.
     */
    public function createCopy(string $name, string $rootDirectory): self
    {
        $copy = (new self())
            ->setName($name)
            ->setActive(false)
            ->setDebugLog($this->debugLog)
            ->setHost($this->host)
            ->setPort($this->port)
            ->setUsername($this->username)
            ->setAuthType($this->authType)
            ->setPasswordEncrypted($this->passwordEncrypted)
            ->setPrivateKeyEncrypted($this->privateKeyEncrypted)
            ->setPrivateKeyPassphraseEncrypted($this->privateKeyPassphraseEncrypted)
            ->setHostKeyFingerprint($this->hostKeyFingerprint)
            ->setRootDirectory($rootDirectory)
            ->setRemoteRootDirectory($this->remoteRootDirectory)
            ->setIntervalMinutes($this->intervalMinutes)
            ->setTimeoutSeconds($this->timeoutSeconds);

        foreach ($this->directories as $directory) {
            $copy->addDirectory((new EdiDirectory())
                ->setDirection($directory->getDirection())
                ->setRemotePath($directory->getRemotePath())
                ->setLocalPath($directory->getLocalPath())
                ->setFilePattern($directory->getFilePattern())
                ->setRemoteAfterDownload($directory->getRemoteAfterDownload())
                ->setUploadWithTempName($directory->isUploadWithTempName())
                ->setOverwriteExisting($directory->isOverwriteExisting())
                ->setPriority($directory->getPriority()));
        }

        return $copy;
    }

    public function getDirectories(): Collection { return $this->directories; }

    public function addDirectory(EdiDirectory $directory): static
    {
        if (!$this->directories->contains($directory)) {
            $this->directories->add($directory);
            $directory->setConnection($this);
        }

        return $this;
    }

    public function removeDirectory(EdiDirectory $directory): static
    {
        $this->directories->removeElement($directory);

        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
