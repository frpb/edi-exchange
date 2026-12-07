<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[UniqueEntity('username', message: 'Dieser Benutzername ist bereits vergeben.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    #[Assert\NotBlank(message: 'Bitte einen Benutzernamen eingeben.')]
    #[Assert\Length(max: 100, maxMessage: 'Höchstens {{ limit }} Zeichen.')]
    private string $username = '';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    /** Gehashtes Passwort */
    #[ORM\Column]
    private string $password = '';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $passwordChangedAt = null;

    /**
     * TOTP-Geheimnis für die Zwei-Faktor-Anmeldung (Authenticator-App), verschlüsselt mit
     * EDI_ENCRYPTION_KEY (siehe SecretEncryptor). NULL = MFA nicht eingerichtet.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $totpSecretEncrypted = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $mfaEnabledAt = null;

    /** @var list<string> Hashes (password_hash) der noch nicht benutzten Backup-Codes */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $backupCodes = null;

    /**
     * Entschlüsseltes TOTP-Geheimnis – wird NICHT gespeichert, sondern beim Laden aus der
     * Datenbank von App\EventListener\UserTotpSecretListener gesetzt.
     */
    private ?string $totpSecret = null;

    public function __construct(string $username = '', array $roles = ['ROLE_ADMIN'])
    {
        $this->username = $username;
        $this->roles = $roles;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getUsername(): string { return $this->username; }
    public function setUsername(string $username): static { $this->username = trim($username); return $this; }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): static { $this->roles = $roles; return $this; }

    /** Administrator (voller Funktionsumfang) oder Benutzer (nur ansehen + Verbindungen ein-/ausschalten) */
    public function isAdmin(): bool
    {
        return \in_array(self::ROLE_ADMIN, $this->roles, true);
    }

    public function setAdmin(bool $admin): static
    {
        $this->roles = $admin ? [self::ROLE_ADMIN] : [];

        return $this;
    }

    public const ROLE_ADMIN = 'ROLE_ADMIN';

    public function getPassword(): string { return $this->password; }

    public function setPassword(string $hashedPassword): static
    {
        $this->password = $hashedPassword;
        $this->passwordChangedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getPasswordChangedAt(): ?\DateTimeImmutable { return $this->passwordChangedAt; }

    // ---------------------------------------------------------------------------------------
    // Zwei-Faktor-Anmeldung (TOTP + Backup-Codes)
    // ---------------------------------------------------------------------------------------

    public function isMfaEnabled(): bool
    {
        return null !== $this->totpSecretEncrypted;
    }

    public function getMfaEnabledAt(): ?\DateTimeImmutable { return $this->mfaEnabledAt; }

    /**
     * MFA aktivieren.
     *
     * @param string $encryptedSecret Geheimnis verschlüsselt (für die Datenbank)
     * @param string $plainSecret     Geheimnis im Klartext (nur für diesen Request)
     */
    public function enableTotp(string $encryptedSecret, string $plainSecret): static
    {
        $this->totpSecretEncrypted = $encryptedSecret;
        $this->totpSecret = $plainSecret;
        $this->mfaEnabledAt = new \DateTimeImmutable();

        return $this;
    }

    /** MFA abschalten (Geheimnis und Backup-Codes werden gelöscht). */
    public function disableMfa(): static
    {
        $this->totpSecretEncrypted = null;
        $this->totpSecret = null;
        $this->mfaEnabledAt = null;
        $this->backupCodes = null;

        return $this;
    }

    public function getTotpSecretEncrypted(): ?string { return $this->totpSecretEncrypted; }

    /** Nur für UserTotpSecretListener (nach dem Laden aus der Datenbank). */
    public function setDecryptedTotpSecret(?string $secret): void
    {
        $this->totpSecret = $secret;
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        // Bewusst am gespeicherten (verschlüsselten) Wert festgemacht: Lässt sich das Geheimnis nicht
        // entschlüsseln, bleibt MFA trotzdem aktiv und die Anmeldung schlägt fehl (statt MFA zu umgehen).
        return $this->isMfaEnabled();
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->username;
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        if (!$this->isMfaEnabled()) {
            return null;
        }
        if (null === $this->totpSecret) {
            throw new \RuntimeException('Das MFA-Geheimnis konnte nicht entschlüsselt werden (falscher EDI_ENCRYPTION_KEY?).');
        }

        return new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    public function countBackupCodes(): int
    {
        return \count($this->backupCodes ?? []);
    }

    /**
     * Neue Backup-Codes setzen (alte werden ungültig).
     *
     * @param list<string> $plainCodes
     */
    public function setBackupCodes(array $plainCodes): static
    {
        $this->backupCodes = array_map(
            static fn (string $c) => password_hash(self::normalizeBackupCode($c), PASSWORD_DEFAULT),
            $plainCodes,
        );

        return $this;
    }

    public function isBackupCode(string $code): bool
    {
        return null !== $this->findBackupCode($code);
    }

    public function invalidateBackupCode(string $code): void
    {
        $key = $this->findBackupCode($code);
        if (null !== $key) {
            unset($this->backupCodes[$key]);
            $this->backupCodes = array_values($this->backupCodes);
        }
    }

    private function findBackupCode(string $code): ?int
    {
        $code = self::normalizeBackupCode($code);
        // Schnell aussortieren: TOTP-Codes (6 Ziffern) sind keine Backup-Codes
        if (self::BACKUP_CODE_LENGTH !== \strlen($code)) {
            return null;
        }
        foreach ($this->backupCodes ?? [] as $key => $hash) {
            if (password_verify($code, $hash)) {
                return $key;
            }
        }

        return null;
    }

    public const BACKUP_CODE_LENGTH = 10;

    /** Groß-/Kleinschreibung, Leerzeichen und Bindestriche spielen bei der Eingabe keine Rolle. */
    public static function normalizeBackupCode(string $code): string
    {
        return strtoupper(str_replace([' ', '-'], '', trim($code)));
    }

    /** Kein Klartext-Passwort im Objekt gespeichert. */
    public function eraseCredentials(): void
    {
    }

    /** Nur einen Hash des Passworts in die Session schreiben (Symfony >= 7.3). */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);
        // MFA-Geheimnisse gehören nicht in die Session (der Benutzer wird pro Request neu geladen)
        unset($data["\0".self::class."\0totpSecret"], $data["\0".self::class."\0totpSecretEncrypted"], $data["\0".self::class."\0backupCodes"]);

        return $data;
    }
}
