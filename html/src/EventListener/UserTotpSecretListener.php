<?php

namespace App\EventListener;

use App\Entity\User;
use App\Service\SecretEncryptor;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;

/**
 * Entschlüsselt das TOTP-Geheimnis eines Benutzers direkt nach dem Laden aus der Datenbank.
 * In der Datenbank liegt es nur verschlüsselt (libsodium, EDI_ENCRYPTION_KEY).
 */
#[AsEntityListener(event: Events::postLoad, method: 'postLoad', entity: User::class)]
final class UserTotpSecretListener
{
    public function __construct(
        private readonly SecretEncryptor $encryptor,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function postLoad(User $user): void
    {
        if (!$user->isMfaEnabled()) {
            return;
        }
        try {
            $user->setDecryptedTotpSecret($this->encryptor->decrypt($user->getTotpSecretEncrypted()));
        } catch (\RuntimeException $e) {
            // MFA bleibt aktiv, die Anmeldung schlägt dann fehl (kein Umgehen der MFA).
            // Abhilfe: php bin/console app:user:mfa-reset <benutzer>
            $this->logger->error('MFA-Geheimnis von Benutzer "{user}" nicht entschlüsselbar: {msg}', [
                'user' => $user->getUserIdentifier(),
                'msg' => $e->getMessage(),
            ]);
            $user->setDecryptedTotpSecret(null);
        }
    }
}
