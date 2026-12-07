<?php

namespace App\Tests\Integration;

use App\Entity\EdiConnection;
use App\Entity\EdiDirectory;
use App\Enum\Direction;
use App\Enum\RemoteAfterDownload;
use App\Enum\TransferStatus;
use App\Entity\TransferLog;
use App\Service\EdiTransferService;
use App\Service\SecretEncryptor;
use App\Tests\DatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use phpseclib3\Net\SFTP;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Läuft nur mit einem echten SFTP-Server, z. B.:
 *   docker run -d -p 2222:22 atmoz/sftp:alpine edi:edi:1001::upload/in,upload/out
 *   EDI_TEST_SFTP=127.0.0.1:2222:edi:edi php bin/phpunit tests/Integration
 */
class EdiTransferServiceTest extends KernelTestCase
{
    use DatabaseTrait;

    private string $host;
    private int $port;
    private string $user;
    private string $pass;

    protected function setUp(): void
    {
        $cfg = getenv('EDI_TEST_SFTP');
        if (!$cfg) {
            self::markTestSkipped('EDI_TEST_SFTP nicht gesetzt (host:port:user:pass).');
        }
        [$this->host, $port, $this->user, $this->pass] = explode(':', $cfg, 4);
        $this->port = (int) $port;
        self::bootKernel();
        self::resetDatabase(static::getContainer()->get(EntityManagerInterface::class));
        (new Filesystem())->remove(static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test');
    }

    public function testFullExchange(): void
    {
        $sftp = new SFTP($this->host, $this->port);
        self::assertTrue($sftp->login($this->user, $this->pass));
        foreach (['/upload/out', '/upload/in', '/upload/out/save'] as $d) {
            foreach ((array) $sftp->nlist($d) as $f) {
                if (!in_array($f, ['.', '..', 'save'], true) && !$sftp->is_dir("$d/$f")) {
                    $sftp->delete("$d/$f");
                }
            }
        }
        $sftp->put('/upload/out/ORDERS_1.edi', 'UNA:+.? \'UNB+...');
        $sftp->put('/upload/out/ignore.txt', 'x');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $enc = static::getContainer()->get(SecretEncryptor::class);
        $c = (new EdiConnection())->setName('it')->setHost($this->host)->setPort($this->port)
            ->setUsername($this->user)->setPasswordEncrypted($enc->encrypt($this->pass))->setRootDirectory('it');
        $c->addDirectory((new EdiDirectory())->setDirection(Direction::Inbound)->setRemotePath('/upload/out')
            ->setLocalPath('in')->setFilePattern('*.edi')->setRemoteAfterDownload(RemoteAfterDownload::MoveToSave));
        $c->addDirectory((new EdiDirectory())->setDirection(Direction::Outbound)->setRemotePath('/upload/in')->setLocalPath('out'));
        $em->persist($c);
        $em->flush();

        $root = static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test/it';
        (new Filesystem())->dumpFile("$root/out/INVOIC_1.edi", 'INVOIC');

        $result = static::getContainer()->get(EdiTransferService::class)->process($c);

        self::assertTrue($result->isSuccess(), $result->summary());
        self::assertSame(1, $result->downloaded);
        self::assertSame(1, $result->uploaded);
        self::assertFileExists("$root/in/ORDERS_1.edi");
        self::assertCount(1, glob("$root/in/save/ORDERS_1.edi_*"));
        self::assertCount(1, glob("$root/out/save/INVOIC_1.edi_*"));
        self::assertFileDoesNotExist("$root/out/INVOIC_1.edi");

        $sftp->clearStatCache();
        $remoteSaved = array_filter((array) $sftp->nlist('/upload/out/save'), fn ($f) => str_starts_with($f, 'ORDERS_1.edi_'));
        self::assertCount(1, $remoteSaved);
        self::assertFalse($sftp->file_exists('/upload/out/ORDERS_1.edi'));
        self::assertTrue($sftp->file_exists('/upload/out/ignore.txt'));
        self::assertSame('INVOIC', $sftp->get('/upload/in/INVOIC_1.edi'));
        self::assertNotNull($c->getHostKeyFingerprint());
        self::assertSame('success', $c->getLastStatus());

        // Lauf ohne Dateien wird nur mit Debug-Protokoll eingetragen
        $result = static::getContainer()->get(EdiTransferService::class)->process($c);
        self::assertSame(0, $result->downloaded + $result->uploaded);
        self::assertCount(0, $em->getRepository(TransferLog::class)->findBy(['status' => TransferStatus::Run]));

        $c->setDebugLog(true);
        $result = static::getContainer()->get(EdiTransferService::class)->process($c);
        self::assertTrue($result->isSuccess(), $result->summary());
        self::assertSame(0, $result->downloaded + $result->uploaded);
        $runs = $em->getRepository(TransferLog::class)->findBy(['status' => TransferStatus::Run]);
        self::assertCount(1, $runs);
        self::assertStringContainsString('keine Dateien', $runs[0]->getMessage());
    }
}
