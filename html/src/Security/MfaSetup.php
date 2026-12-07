<?php

namespace App\Security;

use App\Entity\User;
use App\Service\SecretEncryptor;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Doctrine\ORM\EntityManagerInterface;
use ParagonIE\ConstantTime\Base32;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;

/**
 * Einrichtung der Zwei-Faktor-Anmeldung: Geheimnis erzeugen, QR-Code, Code prüfen,
 * aktivieren/deaktivieren und Backup-Codes erzeugen.
 */
final class MfaSetup
{
    public const BACKUP_CODE_COUNT = 10;

    /** Ohne leicht verwechselbare Zeichen (0/O, 1/I/L) */
    private const BACKUP_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly TotpAuthenticatorInterface $totp,
        private readonly SecretEncryptor $encryptor,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Neues TOTP-Geheimnis (160 Bit, Base32 – Standardlänge für Authenticator-Apps). */
    public function generateSecret(): string
    {
        return Base32::encodeUpperUnpadded(random_bytes(20));
    }

    /** otpauth://-Link für die Authenticator-App */
    public function getProvisioningUri(User $user, string $secret): string
    {
        return $this->totp->getQRContent($this->pending($user, $secret));
    }

    /** QR-Code als SVG (wird direkt in die Seite eingebettet, kein externer Dienst). */
    public function getQrCodeSvg(string $content): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd()));

        return $writer->writeString($content);
    }

    public function checkCode(User $user, string $secret, string $code): bool
    {
        return $this->totp->checkCode($this->pending($user, $secret), $code);
    }

    /**
     * MFA aktivieren und Backup-Codes erzeugen.
     *
     * @return list<string> Backup-Codes im Klartext (nur jetzt einmal anzeigen!)
     */
    public function enable(User $user, string $secret): array
    {
        $user->enableTotp((string) $this->encryptor->encrypt($secret), $secret);
        $codes = $this->regenerateBackupCodes($user, false);
        $this->em->flush();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->disableMfa();
        $this->em->flush();
    }

    /** @return list<string> */
    public function regenerateBackupCodes(User $user, bool $flush = true): array
    {
        $codes = [];
        for ($i = 0; $i < self::BACKUP_CODE_COUNT; ++$i) {
            $code = '';
            for ($j = 0; $j < User::BACKUP_CODE_LENGTH; ++$j) {
                $code .= self::BACKUP_CODE_ALPHABET[random_int(0, \strlen(self::BACKUP_CODE_ALPHABET) - 1)];
            }
            $codes[] = substr($code, 0, 5).'-'.substr($code, 5);
        }
        $user->setBackupCodes($codes);
        if ($flush) {
            $this->em->flush();
        }

        return $codes;
    }

    /** Hilfsobjekt, damit während der Einrichtung schon mit dem (noch nicht gespeicherten) Geheimnis geprüft werden kann. */
    private function pending(User $user, string $secret): TwoFactorInterface
    {
        return new class($user->getUserIdentifier(), $secret) implements TwoFactorInterface {
            public function __construct(private readonly string $username, private readonly string $secret)
            {
            }

            public function isTotpAuthenticationEnabled(): bool
            {
                return true;
            }

            public function getTotpAuthenticationUsername(): string
            {
                return $this->username;
            }

            public function getTotpAuthenticationConfiguration(): TotpConfigurationInterface
            {
                return new TotpConfiguration($this->secret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
            }
        };
    }
}
