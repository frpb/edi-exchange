<?php

namespace App\Tests\Service;

use App\Entity\EdiConnection;
use App\Entity\TransferLog;
use App\Enum\Direction;
use App\Enum\TransferStatus;
use App\Service\SaveArchiver;
use App\Tests\DatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

class SaveArchiverTest extends KernelTestCase
{
    use DatabaseTrait;

    private string $data;
    private string $archive;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($this->em);
        $this->data = static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test';
        $this->archive = static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test_archiv';
        (new Filesystem())->remove([$this->data, $this->archive]);
    }

    public function testArchivesOldSaveFilesWithLogs(): void
    {
        $now = new \DateTimeImmutable('2026-12-01 02:30:00');
        $c = (new EdiConnection())->setName('Partner Müller')->setHost('h')->setUsername('u')->setRootDirectory('mueller');
        $this->em->persist($c);
        $this->em->flush();

        $this->file('mueller/in/save/ORDERS_1.edi_20261001-100000', '2026-10-01 10:00');
        $this->file('mueller/out/save/INVOIC 2.edi_20261020-120000', '2026-10-20 12:00');
        $this->file('alt-geloescht/in/save/X.edi', '2026-09-15 08:00');      // Verbindung gibt es nicht mehr
        $this->file('mueller/in/save/NEU.edi', '2026-11-25 09:00');           // jünger als 30 Tage -> bleibt
        $this->file('mueller/in/ORDERS_9.edi', '2026-09-01 09:00');           // nicht in save -> bleibt

        foreach (['2026-09-15 08:00', '2026-10-01 10:00', '2026-11-25 09:00'] as $i => $ts) {
            $this->em->persist(new TransferLog($c, TransferStatus::Success, Direction::Inbound, 'F'.$i.'.edi', 10, 'ok; "zitiert"'));
        }
        $this->em->flush();
        $conn = $this->em->getConnection();
        $ids = $conn->fetchFirstColumn('SELECT id FROM transfer_log ORDER BY id');
        foreach (['2026-09-15 08:00:00', '2026-10-01 10:00:00', '2026-11-25 09:00:00'] as $i => $ts) {
            $conn->executeStatement('UPDATE transfer_log SET created_at = ? WHERE id = ?', [$ts, $ids[$i]]);
        }
        $this->em->clear();

        $archiver = static::getContainer()->get(SaveArchiver::class);
        self::assertTrue($archiver->isDueThisMonth($now));
        $result = $archiver->archive(30, $now);
        $archiver->markRun($now);

        self::assertSame(3, $result['count']);
        self::assertSame($this->archive.'/edi-save_2026-09-15_bis_2026-10-31.tar.gz', $result['archive']);
        self::assertFileExists($result['archive']);
        self::assertFileDoesNotExist($this->data.'/mueller/in/save/ORDERS_1.edi_20261001-100000');
        self::assertFileDoesNotExist($this->data.'/alt-geloescht/in/save/X.edi');
        self::assertFileExists($this->data.'/mueller/in/save/NEU.edi');
        self::assertFileExists($this->data.'/mueller/in/ORDERS_9.edi');

        $list = (new Process(['tar', '-tzf', $result['archive']]))->mustRun()->getOutput();
        self::assertStringContainsString('mueller/in/save/ORDERS_1.edi_20261001-100000', $list);
        self::assertStringContainsString('mueller/out/save/INVOIC 2.edi_20261020-120000', $list);
        self::assertStringContainsString('alt-geloescht/in/save/X.edi', $list);
        self::assertStringContainsString('protokoll/mueller.csv', $list);

        // Protokoll: alle Einträge vor dem Stichtag 01.11.
        $csv = (new Process(['tar', '-xzOf', $result['archive'], 'protokoll/mueller.csv']))->mustRun()->getOutput();
        self::assertStringStartsWith("\xEF\xBB\xBFZeit;Verbindung;", $csv);
        self::assertStringContainsString('"15.09.2026 08:00:00";"Partner Müller";"Eingehend (Download)";F0.edi;10;OK;', $csv);
        self::assertStringContainsString('01.10.2026 10:00:00', $csv);
        self::assertStringNotContainsString('25.11.2026', $csv);

        // Protokolleintrag zur Archivierung bei der Verbindung
        $logs = $this->em->getRepository(TransferLog::class)->findBy(['connection' => $c]);
        self::assertStringContainsString('2 Datei(en) aus save', end($logs)->getMessage());

        // Im selben Monat nicht noch einmal, im nächsten wieder
        self::assertFalse($archiver->isDueThisMonth($now->modify('+10 days')));
        self::assertTrue($archiver->isDueThisMonth(new \DateTimeImmutable('2027-01-01 02:30')));

        // Zweiter Lauf ohne alte Dateien und ohne neues Protokoll: kein neues Archiv
        self::assertSame(0, $archiver->archive(30, $now)['count']);
        self::assertCount(1, glob($this->archive.'/*.tar.gz'));
        self::assertEquals(new \DateTimeImmutable('2026-11-01 00:00'), $archiver->getLogsArchivedUntil());

        // Nächster Monat: keine alten Dateien mehr, aber Protokoll vom 25.11. -> Archiv nur mit Protokoll,
        // ab dem Ende des letzten Archivs (kein Eintrag doppelt)
        (new Filesystem())->remove($this->data.'/mueller/in/save/NEU.edi');
        $result = $archiver->archive(30, new \DateTimeImmutable('2027-01-01 02:30'));
        self::assertSame(0, $result['count']);
        self::assertSame($this->archive.'/edi-save_2026-11-01_bis_2026-12-01.tar.gz', $result['archive']);
        $csv = (new Process(['tar', '-xzOf', $result['archive'], 'protokoll/mueller.csv']))->mustRun()->getOutput();
        self::assertStringContainsString('25.11.2026 09:00:00', $csv);
        self::assertStringNotContainsString('01.10.2026', $csv);
    }

    public function testLogPurgeOnlyDeletesArchivedEntries(): void
    {
        $c = (new EdiConnection())->setName('P')->setHost('h')->setUsername('u')->setRootDirectory('p');
        $this->em->persist($c);
        $this->em->persist(new TransferLog($c, TransferStatus::Success, message: 'alt'));
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE transfer_log SET created_at = '2020-01-01 10:00:00'");
        $this->em->clear();

        $purge = static::getContainer()->get(\App\MessageHandler\PurgeTransferLogsHandler::class);
        // Noch nie archiviert -> nichts löschen, obwohl älter als die Aufbewahrungsfrist
        $purge(new \App\Message\PurgeTransferLogs());
        self::assertSame(1, $this->em->getRepository(TransferLog::class)->count([]));

        // Nach dem Archivieren darf gelöscht werden
        $result = static::getContainer()->get(SaveArchiver::class)->archive(30);
        $csv = (new Process(['tar', '-xzOf', $result['archive'], 'protokoll/p.csv']))->mustRun()->getOutput();
        self::assertStringContainsString('01.01.2020 10:00:00', $csv);
        $purge(new \App\Message\PurgeTransferLogs());
        self::assertSame(0, $this->em->getRepository(TransferLog::class)->count([]));
    }

    public function testFailureIsLoggedAndNothingDeleted(): void
    {
        $c = (new EdiConnection())->setName('P')->setHost('h')->setUsername('u')->setRootDirectory('p');
        $this->em->persist($c);
        $this->em->flush();
        $this->file('p/in/save/A.edi', '2026-09-01 10:00');
        // Archiv-Ordner nicht anlegbar (simuliert z. B. volles/defektes Laufwerk)
        (new Filesystem())->dumpFile($this->archive, 'kein Ordner');

        $handler = static::getContainer()->get(\App\MessageHandler\ArchiveSaveFilesHandler::class);
        $handler(new \App\Message\ArchiveSaveFiles());

        self::assertFileExists($this->data.'/p/in/save/A.edi');
        $errors = $this->em->getRepository(TransferLog::class)->findBy(['status' => TransferStatus::Error]);
        self::assertCount(1, $errors);
        self::assertStringContainsString('Archivierung der save-Ordner fehlgeschlagen', $errors[0]->getMessage());
        self::assertStringContainsString('es wurde nichts gelöscht', $errors[0]->getMessage());

        // Nicht als erledigt markiert -> nächster Tag versucht es erneut und klappt
        (new Filesystem())->remove($this->archive);
        $archiver = static::getContainer()->get(SaveArchiver::class);
        self::assertTrue($archiver->isDueThisMonth());
        $handler(new \App\Message\ArchiveSaveFiles());
        self::assertFileDoesNotExist($this->data.'/p/in/save/A.edi');
        self::assertFalse($archiver->isDueThisMonth());
    }

    private function file(string $relative, string $mtime): void
    {
        (new Filesystem())->dumpFile($this->data.'/'.$relative, 'inhalt '.$relative);
        touch($this->data.'/'.$relative, (new \DateTimeImmutable($mtime))->getTimestamp());
    }
}
