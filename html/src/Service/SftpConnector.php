<?php

namespace App\Service;

use App\Entity\EdiConnection;
use App\Enum\AuthType;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

/**
 * Baut eine authentifizierte SFTP-Verbindung auf und prüft den Host-Key.
 */
class SftpConnector
{
    public function __construct(
        private readonly SecretEncryptor $encryptor,
    ) {
    }

    /**
     * @return array{0: SFTP, 1: string} SFTP-Verbindung und SHA256-Fingerprint des Host-Keys
     */
    public function connect(EdiConnection $connection): array
    {
        $sftp = new SFTP($connection->getHost(), $connection->getPort(), $connection->getTimeoutSeconds());

        $hostKey = $sftp->getServerPublicHostKey();
        if (false === $hostKey || '' === $hostKey) {
            throw new \RuntimeException(sprintf('Keine Verbindung zu %s:%d möglich.', $connection->getHost(), $connection->getPort()));
        }
        $fingerprint = self::fingerprint($hostKey);

        $expected = $connection->getHostKeyFingerprint();
        if (null !== $expected && !hash_equals($expected, $fingerprint)) {
            $sftp->disconnect();
            throw new \RuntimeException(sprintf('Host-Key stimmt nicht überein! Erwartet %s, erhalten %s. Verbindung abgebrochen.', $expected, $fingerprint));
        }

        $credential = match ($connection->getAuthType()) {
            AuthType::Password => (string) $this->encryptor->decrypt($connection->getPasswordEncrypted()),
            AuthType::PrivateKey => $this->loadPrivateKey($connection),
        };

        if (!$sftp->login($connection->getUsername(), $credential)) {
            $sftp->disconnect();
            throw new \RuntimeException(sprintf('Anmeldung als "%s" fehlgeschlagen.', $connection->getUsername()));
        }

        return [$sftp, $fingerprint];
    }

    private function loadPrivateKey(EdiConnection $connection): \phpseclib3\Crypt\Common\PrivateKey
    {
        $pem = $this->encryptor->decrypt($connection->getPrivateKeyEncrypted());
        if (null === $pem) {
            throw new \RuntimeException('Kein Private Key hinterlegt.');
        }
        $passphrase = $this->encryptor->decrypt($connection->getPrivateKeyPassphraseEncrypted());
        $key = PublicKeyLoader::load($pem, $passphrase ?? false);
        if (!$key instanceof \phpseclib3\Crypt\Common\PrivateKey) {
            throw new \RuntimeException('Der hinterlegte Schlüssel ist kein Private Key.');
        }

        return $key;
    }

    /** OpenSSH-kompatibler Fingerprint, z. B. "SHA256:abc..." */
    public static function fingerprint(string $hostKey): string
    {
        $parts = explode(' ', trim($hostKey));
        $blob = base64_decode($parts[1] ?? $parts[0], true);
        if (false === $blob) {
            throw new \RuntimeException('Host-Key konnte nicht gelesen werden.');
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }
}
