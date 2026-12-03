<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Verschlüsselt Zugangsdaten (Passwörter, Private Keys) symmetrisch mit libsodium,
 * damit sie nicht im Klartext in der Datenbank liegen.
 */
final class SecretEncryptor
{
    private const PREFIX = 'v1:';

    private string $key;

    public function __construct(
        #[Autowire('%env(EDI_ENCRYPTION_KEY)%')] string $encryptionKey,
    ) {
        if ('' === trim($encryptionKey)) {
            throw new \RuntimeException('EDI_ENCRYPTION_KEY ist nicht gesetzt.');
        }
        // Beliebig langer Schlüssel -> 32 Byte
        $this->key = sodium_crypto_generichash($encryptionKey, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public function encrypt(?string $plain): ?string
    {
        if (null === $plain || '' === $plain) {
            return null;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX.base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(?string $encrypted): ?string
    {
        if (null === $encrypted || '' === $encrypted) {
            return null;
        }
        if (!str_starts_with($encrypted, self::PREFIX)) {
            throw new \RuntimeException('Unbekanntes Format des verschlüsselten Werts.');
        }
        $raw = base64_decode(substr($encrypted, \strlen(self::PREFIX)), true);
        if (false === $raw || \strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Verschlüsselter Wert ist beschädigt.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        if (false === $plain) {
            throw new \RuntimeException('Entschlüsselung fehlgeschlagen (falscher EDI_ENCRYPTION_KEY?).');
        }

        return $plain;
    }
}
