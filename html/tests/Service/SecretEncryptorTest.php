<?php

namespace App\Tests\Service;

use App\Service\SecretEncryptor;
use PHPUnit\Framework\TestCase;

class SecretEncryptorTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $enc = new SecretEncryptor('k1');
        $cipher = $enc->encrypt('geheim');

        self::assertNotNull($cipher);
        self::assertStringNotContainsString('geheim', $cipher);
        self::assertNotSame($cipher, $enc->encrypt('geheim'), 'Nonce muss zufällig sein');
        self::assertSame('geheim', $enc->decrypt($cipher));
        self::assertNull($enc->encrypt(''));
        self::assertNull($enc->decrypt(null));
    }

    public function testWrongKeyFails(): void
    {
        $cipher = (new SecretEncryptor('k1'))->encrypt('geheim');

        $this->expectException(\RuntimeException::class);
        (new SecretEncryptor('k2'))->decrypt($cipher);
    }
}
