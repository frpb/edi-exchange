<?php

namespace App\Tests\Service;

use App\Service\DiskUsage;
use App\Service\LocalStorage;
use PHPUnit\Framework\TestCase;

final class DiskUsageTest extends TestCase
{
    public function testSameFilesystemGivesOneVolume(): void
    {
        $base = sys_get_temp_dir().'/disk-usage-'.bin2hex(random_bytes(4));
        mkdir($base.'/prod', 0777, true);
        mkdir($base.'/archiv');
        try {
            $volumes = (new DiskUsage(new LocalStorage($base.'/prod'), $base.'/archiv'))->volumes();

            self::assertCount(1, $volumes);
            self::assertSame('EDI-Laufwerk', $volumes[0]['label']);
            self::assertGreaterThan(0, $volumes[0]['total']);
            self::assertSame($volumes[0]['total'] - $volumes[0]['free'], $volumes[0]['used']);
            self::assertContains($volumes[0]['level'], ['ok', 'warn', 'critical']);
        } finally {
            rmdir($base.'/archiv');
            rmdir($base.'/prod');
            rmdir($base);
        }
    }

    public function testMissingDirectoriesGiveNothing(): void
    {
        $missing = sys_get_temp_dir().'/does-not-exist-'.bin2hex(random_bytes(4));

        self::assertSame([], (new DiskUsage(new LocalStorage($missing.'/prod'), $missing.'/archiv'))->volumes());
    }
}
