<?php

namespace App\Tests\Service;

use App\Entity\EdiConnection;
use App\Entity\EdiDirectory;
use App\Enum\Direction;
use App\Service\LocalStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class LocalStorageTest extends TestCase
{
    private string $dir;
    private LocalStorage $storage;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/edi-test-'.bin2hex(random_bytes(4));
        $this->storage = new LocalStorage($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function directory(string $local, Direction $direction = Direction::Outbound, string $pattern = '*'): EdiDirectory
    {
        $c = (new EdiConnection())->setName('t')->setRootDirectory('partner');
        $d = (new EdiDirectory())->setDirection($direction)->setRemotePath('/x')->setLocalPath($local)->setFilePattern($pattern);
        $c->addDirectory($d);

        return $d;
    }

    public function testStructureIsCreatedBelowRoot(): void
    {
        $d = $this->directory('out/orders');
        $this->storage->ensureStructure($d->getConnection());

        self::assertDirectoryExists($this->dir.'/partner/out/orders/save');
        self::assertSame($this->dir.'/partner/out/orders/save', $this->storage->getSavePath($d));
    }

    public function testPathTraversalIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->storage->getDirectoryPath($this->directory('../other'));
    }

    public function testOutgoingFilesAreFilteredAndMovedToSave(): void
    {
        $d = $this->directory('out', pattern: '*.edi');
        $this->storage->ensureStructure($d->getConnection());
        $base = $this->dir.'/partner/out';
        foreach (['a.edi', 'b.edi', 'c.txt', '.hidden.edi', 'd.edi.part'] as $f) {
            file_put_contents("$base/$f", $f);
            touch("$base/$f", time() - 60);
        }
        file_put_contents("$base/young.edi", 'x'); // zu jung

        $files = $this->storage->listOutgoingFiles($d, 10);
        self::assertSame(["$base/a.edi", "$base/b.edi"], $files);

        $target = $this->storage->moveToSave($d, "$base/a.edi");
        // save-Dateien bekommen immer einen Zeitstempel-Suffix: a.edi_JJJJMMTT_HHMMSS
        self::assertMatchesRegularExpression('#^'.preg_quote("$base/save/a.edi_", '#').'\d{8}_\d{6}$#', $target);
        self::assertFileDoesNotExist("$base/a.edi");

        // gleicher Name erneut -> eindeutiger Name, nichts wird überschrieben
        file_put_contents("$base/a.edi", 'neu');
        $target2 = $this->storage->moveToSave($d, "$base/a.edi");
        self::assertNotSame($target, $target2);
        self::assertStringEqualsFile($target, 'a.edi');
        self::assertStringEqualsFile($target2, 'neu');
    }

    public function testSanitizeFileName(): void
    {
        self::assertSame('.._etc_passwd', LocalStorage::sanitizeFileName('../etc/passwd'));
        $this->expectException(\RuntimeException::class);
        LocalStorage::sanitizeFileName('..');
    }
}
