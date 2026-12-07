<?php

namespace App\Service;

use App\Entity\TransferLog;
use App\Enum\TransferStatus;
use App\Repository\EdiConnectionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Archiviert alte Dateien aus den lokalen save-Ordnern aller Verbindungen.
 *
 * Alle Dateien, die älter als EDI_SAVE_ARCHIVE_DAYS Tage sind, werden in EIN tar.gz-Archiv gepackt
 * (Pfade relativ zu EDI_DATA_DIR, also z. B. "partner-mueller/in/save/ORDERS_1.edi_20261103-101500").
 * Zusätzlich enthält das Archiv das Übertragungsprotokoll seit dem letzten Archiv als CSV je Verbindung
 * ("protokoll/<root>.csv"). Die tägliche Bereinigung des Protokolls (EDI_LOG_RETENTION_DAYS) löscht nur
 * Einträge, die bereits in einem Archiv stecken – so geht kein Protokoll verloren.
 * im Archiv-Ordner abgelegt (Name enthält Zeitraum von–bis) und erst nach erfolgreicher Prüfung
 * des Archivs aus den save-Ordnern gelöscht.
 *
 * Automatisch einmal pro Monat (Scheduler), von Hand mit: bin/console app:save:archive
 */
final class SaveArchiver
{
    /** Datei im Archiv-Ordner, in der der Monat des letzten automatischen Laufs steht */
    private const MARKER = '.letzter-lauf';
    /** Datei im Archiv-Ordner: Zeitpunkt, bis zu dem das Protokoll archiviert ist */
    private const LOGS_MARKER = '.protokoll-archiviert-bis';

    private Filesystem $fs;

    public function __construct(
        private readonly LocalStorage $storage,
        private readonly EdiConnectionRepository $connections,
        private readonly EntityManagerInterface $em,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $ediLogger,
        #[Autowire('%env(int:EDI_SAVE_ARCHIVE_DAYS)%')] private readonly int $days,
        #[Autowire('%env(resolve:EDI_ARCHIVE_DIR)%')] private readonly string $archiveDir,
    ) {
        $this->fs = new Filesystem();
    }

    public function getDays(): int
    {
        return $this->days;
    }

    public function getArchiveDir(): string
    {
        return rtrim($this->archiveDir, '/');
    }

    /** Für den monatlichen Lauf: ist in diesem Kalendermonat schon archiviert worden? */
    public function isDueThisMonth(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        $marker = $this->getArchiveDir().'/'.self::MARKER;

        return $this->days > 0 && (!is_file($marker) || trim((string) file_get_contents($marker)) !== $now->format('Y-m'));
    }

    public function markRun(\DateTimeImmutable $now = new \DateTimeImmutable()): void
    {
        $this->fs->dumpFile($this->getArchiveDir().'/'.self::MARKER, $now->format('Y-m')."\n");
    }

    /**
     * Alle Dateien in den save-Ordnern durchgehen, die älter als $days Tage sind.
     * Arbeitet als Generator, damit auch sehr viele Dateien keinen Speicher kosten.
     *
     * @return \Generator<array{path: string, relative: string, mtime: int, size: int}>
     */
    public function iterateFiles(int $days, \DateTimeImmutable $now = new \DateTimeImmutable()): \Generator
    {
        $dataDir = $this->storage->getDataDir();
        if (!is_dir($dataDir)) {
            return;
        }
        $cutoff = $this->cutoff($days, $now)->getTimestamp();
        $archiveDir = Path::canonicalize($this->getArchiveDir());

        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dataDir, \FilesystemIterator::SKIP_DOTS),
                // Archiv-Ordner und symbolische Links nicht durchsuchen
                static fn (\SplFileInfo $f) => !$f->isLink() && !($f->isDir() && Path::canonicalize($f->getPathname()) === $archiveDir),
            ),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,   // unlesbare Ordner überspringen statt abzubrechen
        );
        $prefix = \strlen($dataDir) + 1;
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || LocalStorage::SAVE_DIR !== basename($file->getPath()) || $file->getMTime() >= $cutoff) {
                continue;
            }
            yield [
                'path' => $file->getPathname(),
                'relative' => substr($file->getPathname(), $prefix),
                'mtime' => $file->getMTime(),
                'size' => $file->getSize(),
            ];
        }
    }

    /**
     * Kennzahlen zu den Dateien, die archiviert würden (für --dry-run).
     *
     * @return array{count: int, bytes: int, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, examples: list<string>}
     */
    public function preview(int $days, \DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $stats = ['count' => 0, 'bytes' => 0, 'min' => null, 'max' => null, 'perRoot' => []];
        $examples = [];
        foreach ($this->iterateFiles($days, $now) as $f) {
            $this->addToStats($stats, $f);
            if (\count($examples) < 20) {
                $examples[] = $f['relative'];
            }
        }

        return [
            'count' => $stats['count'],
            'bytes' => $stats['bytes'],
            'from' => $this->toDate($stats['min'], $now),
            'to' => $this->toDate($stats['max'], $now),
            'examples' => $examples,
        ];
    }

    /**
     * Archiv erstellen, prüfen und die archivierten Dateien löschen.
     *
     * Speicherschonend auch bei sehr vielen Dateien: Die Dateiliste wird beim Durchsuchen direkt
     * in eine temporäre Datei geschrieben, tar liest sie von dort, die Prüfung zählt die Ausgabe
     * von "tar -t" zeilenweise und das Löschen liest die Liste wieder zeilenweise.
     *
     * @return array{count: int, bytes: int, archive: ?string, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, notDeleted: int}
     */
    public function archive(?int $days = null, \DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $days ??= $this->days;
        $empty = ['count' => 0, 'bytes' => 0, 'archive' => null, 'from' => null, 'to' => null, 'notDeleted' => 0];
        if ($days <= 0) {
            return $empty;
        }

        $lock = $this->lockFactory->createLock('edi-save-archive', 900);
        if (!$lock->acquire()) {
            throw new \RuntimeException('Die Archivierung läuft bereits.');
        }

        // Arbeitsdateien im Archiv-Ordner (gleiches Laufwerk, /tmp im Container ist evtl. klein)
        $work = $this->getArchiveDir().'/.arbeit-'.bin2hex(random_bytes(4));
        $list = $work.'/dateien.lst';
        $partial = null;

        $stats = ['count' => 0, 'bytes' => 0, 'min' => null, 'max' => null, 'perRoot' => []];
        try {
            $this->fs->mkdir([$this->getArchiveDir(), $work.'/protokoll'], 0775);

            // 1) Dateien suchen und Liste NUL-getrennt schreiben (auch Leerzeichen/Sonderzeichen sind sicher)
            $out = fopen($list, 'w');
            foreach ($this->iterateFiles($days, $now) as $f) {
                fwrite($out, $f['relative']."\0");
                $this->addToStats($stats, $f);
                if (0 === $stats['count'] % 10000) {
                    $lock->refresh();
                }
            }
            fclose($out);

            // Zeitraum fürs Protokoll: ab dem Ende des letzten Archivs (beim ersten Mal: ältester Eintrag) bis zum Stichtag.
            // So landet jeder Protokolleintrag genau einmal in einem Archiv, auch aus Zeiten ohne Dateien.
            $cutoff = $this->cutoff($days, $now);
            $logFrom = $this->getLogsArchivedUntil() ?? $this->oldestLogDate();
            $hasLogs = null !== $logFrom && $logFrom < $cutoff && $this->countLogs($logFrom, $cutoff) > 0;

            if (0 === $stats['count'] && !$hasLogs) {
                $this->ediLogger->info('Archivierung: keine Dateien älter als '.$days.' Tage in den save-Ordnern und kein neues Protokoll.');
                $this->setLogsArchivedUntil($cutoff);

                return $empty;
            }

            // Name: von = ältestes Datum (Datei oder Protokoll), bis = Tag vor dem Stichtag
            $candidates = array_filter([$this->toDate($stats['min'], $now), $hasLogs ? $logFrom : null]);
            $from = min($candidates);
            $to = $cutoff->modify('-1 day');

            // Genug Platz? (Obergrenze: unkomprimierte Größe – EDI-Dateien packen meist deutlich kleiner)
            $free = @disk_free_space($this->getArchiveDir());
            if (false !== $free && $free < $stats['bytes']) {
                throw new \RuntimeException(sprintf('Zu wenig Speicherplatz im Archiv-Ordner: %d MB frei, bis zu %d MB benötigt.', $free / 1048576, $stats['bytes'] / 1048576));
            }

            // 2) Protokoll des Zeitraums als CSV je Verbindung
            $logFiles = $hasLogs ? $this->exportLogs($work.'/protokoll', $logFrom, $cutoff) : 0;

            // 3) Archiv schreiben
            $target = $this->freeName(sprintf('edi-save_%s_bis_%s', $from->format('Y-m-d'), $to->format('Y-m-d')));
            $partial = $target.'.part';
            $cmd = ['tar', '-czf', $partial];
            if ($stats['count'] > 0) {
                $cmd = array_merge($cmd, ['-C', $this->storage->getDataDir(), '--null', '--verbatim-files-from', '-T', $list]);
            }
            if ($logFiles > 0) {
                $cmd = array_merge($cmd, ['-C', $work, 'protokoll']);
            }
            $this->runAndKeepLock(new Process($cmd), $lock);

            // 4) Prüfen: Archiv lesbar und vollständig – Einträge zählen, ohne die Ausgabe zu speichern
            $listed = 0;
            $rest = '';
            $this->runAndKeepLock(new Process(['tar', '-tzf', $partial]), $lock, function (string $type, string $buffer) use (&$listed, &$rest) {
                if (Process::OUT !== $type) {
                    return;
                }
                $lines = explode("\n", $rest.$buffer);
                $rest = array_pop($lines);
                foreach ($lines as $line) {
                    if ('' !== $line && !str_ends_with($line, '/')) {
                        ++$listed;
                    }
                }
            });
            $expected = $stats['count'] + $logFiles;
            if ($listed !== $expected) {
                throw new \RuntimeException(sprintf('Archiv unvollständig (%d von %d Dateien) – es wurde nichts gelöscht.', $listed, $expected));
            }
            $this->fs->rename($partial, $target);
            $partial = null;

            // 5) Erst jetzt die archivierten Dateien löschen (Liste zeilenweise lesen)
            $in = fopen($list, 'r');
            $dataDir = $this->storage->getDataDir();
            $n = 0;
            $notDeleted = 0;
            $examples = [];
            while (false !== ($relative = stream_get_line($in, 65535, "\0"))) {
                if ('' !== $relative) {
                    if (!@unlink($dataDir.'/'.$relative) && file_exists($dataDir.'/'.$relative)) {
                        ++$notDeleted;   // z. B. fehlende Schreibrechte
                        if (\count($examples) < 5) {
                            $examples[] = $relative;
                        }
                    }
                    if (0 === ++$n % 10000) {
                        $lock->refresh();
                    }
                }
            }
            fclose($in);
            if ($notDeleted > 0) {
                $this->ediLogger->error(sprintf('Archivierung: %d Datei(en) sind im Archiv, konnten aber nicht gelöscht werden (Rechte?), z. B. %s',
                    $notDeleted, implode(', ', $examples)));
            }

            $this->setLogsArchivedUntil($cutoff);
            $this->logResult($stats['perRoot'], $target, $days);

            return [
                'count' => $stats['count'],
                'bytes' => $stats['bytes'],
                'archive' => $target,
                'from' => $from,
                'to' => $to,
                'notDeleted' => $notDeleted,
            ];
        } catch (\Throwable $e) {
            // Nichts wurde gelöscht (das passiert erst nach erfolgreicher Prüfung des Archivs).
            // Fehler sichtbar im Protokoll der Oberfläche eintragen und weiterwerfen.
            $this->logFailure($e, $stats['perRoot']);

            throw $e;
        } finally {
            try {
                $this->fs->remove(array_filter([$work, $partial]));
            } catch (\Throwable) {
                // Aufräumen ist nicht kritisch
            }
            $lock->release();
        }
    }

    /** Prozess ausführen und währenddessen die Sperre verlängern (tar kann bei vielen Dateien lange laufen). */
    private function runAndKeepLock(Process $process, LockInterface $lock, ?callable $callback = null): void
    {
        $process->setTimeout(null)->start($callback);
        $lastRefresh = time();
        while ($process->isRunning()) {
            usleep(200_000);
            if (time() - $lastRefresh >= 60) {
                $lock->refresh();
                $lastRefresh = time();
            }
        }
        if (!$process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }
    }

    /** Stichtag: Beginn des Tages vor X Tagen – alles davor wird archiviert. */
    private function cutoff(int $days, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', $days))->setTime(0, 0);
    }

    /**
     * Bis zu diesem Zeitpunkt (ausschließlich) ist das Protokoll bereits in einem Archiv.
     * Die tägliche Protokoll-Bereinigung löscht nie über diesen Zeitpunkt hinaus.
     */
    public function getLogsArchivedUntil(): ?\DateTimeImmutable
    {
        $file = $this->getArchiveDir().'/'.self::LOGS_MARKER;
        if (!is_file($file)) {
            return null;
        }
        $value = trim((string) file_get_contents($file));

        return '' === $value ? null : new \DateTimeImmutable($value);
    }

    private function setLogsArchivedUntil(\DateTimeImmutable $until): void
    {
        $current = $this->getLogsArchivedUntil();
        if (null === $current || $until > $current) {
            $this->fs->dumpFile($this->getArchiveDir().'/'.self::LOGS_MARKER, $until->format(\DATE_ATOM)."\n");
        }
    }

    private function oldestLogDate(): ?\DateTimeImmutable
    {
        $min = $this->em->createQueryBuilder()->select('MIN(l.createdAt)')->from(TransferLog::class, 'l')->getQuery()->getSingleScalarResult();

        return null === $min ? null : (new \DateTimeImmutable((string) $min))->setTime(0, 0);
    }

    private function countLogs(\DateTimeImmutable $from, \DateTimeImmutable $until): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(l.id)')->from(TransferLog::class, 'l')
            ->where('l.createdAt >= :from')->andWhere('l.createdAt < :until')
            ->setParameter('from', $from)->setParameter('until', $until)
            ->getQuery()->getSingleScalarResult();
    }

    private function addToStats(array &$stats, array $f): void
    {
        ++$stats['count'];
        $stats['bytes'] += $f['size'];
        $stats['min'] = null === $stats['min'] ? $f['mtime'] : min($stats['min'], $f['mtime']);
        $stats['max'] = null === $stats['max'] ? $f['mtime'] : max($stats['max'], $f['mtime']);
        $root = strstr($f['relative'], '/', true) ?: $f['relative'];
        $stats['perRoot'][$root] = ($stats['perRoot'][$root] ?? 0) + 1;
    }

    private function toDate(?int $timestamp, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        return null === $timestamp ? null : (new \DateTimeImmutable('@'.$timestamp))->setTimezone($now->getTimezone());
    }

    /**
     * Schreibt das Protokoll [von, bis) als CSV je Verbindung nach $dir/<root>.csv
     * (Semikolon-getrennt, UTF-8 mit BOM – lässt sich direkt in Excel öffnen).
     *
     * @return int Anzahl geschriebener Dateien
     */
    private function exportLogs(string $dir, \DateTimeImmutable $from, \DateTimeImmutable $until): int
    {
        $written = 0;
        foreach ($this->connections->findBy([], ['name' => 'ASC']) as $connection) {
            $query = $this->em->createQueryBuilder()
                ->select('l')->from(TransferLog::class, 'l')
                ->where('l.connection = :c')->andWhere('l.createdAt >= :from')->andWhere('l.createdAt < :until')
                ->setParameter('c', $connection)->setParameter('from', $from)->setParameter('until', $until)
                ->orderBy('l.createdAt', 'ASC')->addOrderBy('l.id', 'ASC')
                ->getQuery();

            $out = null;
            foreach ($query->toIterable() as $log) {
                /** @var TransferLog $log */
                if (null === $out) {
                    $this->fs->mkdir($dir, 0775);
                    $out = fopen($dir.'/'.$connection->getRootDirectory().'.csv', 'w');
                    fwrite($out, "\xEF\xBB\xBF");
                    fputcsv($out, ['Zeit', 'Verbindung', 'Richtung', 'Datei', 'Größe (Bytes)', 'Status', 'Meldung'], ';', '"', '');
                }
                fputcsv($out, [
                    $log->getCreatedAt()->format('d.m.Y H:i:s'),
                    $connection->getName(),
                    $log->getDirection()?->label() ?? '',
                    $log->getFileName() ?? '',
                    $log->getFileSize() ?? '',
                    match ($log->getStatus()) {
                        TransferStatus::Success => 'OK',
                        TransferStatus::Error => 'Fehler',
                        TransferStatus::Skipped => 'Übersprungen',
                        TransferStatus::Run => 'Verbunden',
                    },
                    $log->getMessage() ?? '',
                ], ';', '"', '');
                $this->em->detach($log);
            }
            if (null !== $out) {
                fclose($out);
                ++$written;
            }
        }

        return $written;
    }

    /**
     * Fehlgeschlagene Archivierung als Fehler ins Protokoll der betroffenen Verbindungen schreiben
     * (sind noch keine Dateien bekannt: bei allen Verbindungen). Taucht damit auch im Dashboard
     * unter "Fehler (24 h)" auf.
     *
     * @param array<string, int> $perRoot
     */
    private function logFailure(\Throwable $e, array $perRoot): void
    {
        $message = sprintf('Archivierung der save-Ordner fehlgeschlagen: %s – es wurde nichts gelöscht. '
            .'Neuer Versuch automatisch morgen um 02:30, oder von Hand: php bin/console app:save:archive', $e->getMessage());
        $this->ediLogger->error($message);
        try {
            foreach ($this->connections->findAll() as $connection) {
                if ([] === $perRoot || isset($perRoot[$connection->getRootDirectory()])) {
                    $this->em->persist(new TransferLog($connection, TransferStatus::Error, null, null, null, $message));
                }
            }
            $this->em->flush();
        } catch (\Throwable) {
            // Datenbank nicht erreichbar o. Ä. – der Fehler steht dann nur in var/log/edi.log
        }
    }

    /**
     * Pro Verbindung einen Protokolleintrag schreiben (anhand des Root-Verzeichnisses).
     *
     * @param array<string, int> $perRoot
     */
    private function logResult(array $perRoot, string $target, int $days): void
    {
        $archiveName = basename($target);
        foreach ($this->connections->findAll() as $connection) {
            $n = $perRoot[$connection->getRootDirectory()] ?? 0;
            if ($n > 0) {
                $this->em->persist(new TransferLog($connection, TransferStatus::Success, null, null, null,
                    sprintf('%d Datei(en) aus save älter als %d Tage archiviert: %s', $n, $days, $archiveName)));
            }
        }
        $this->em->flush();
        $this->ediLogger->info(sprintf('Archivierung: %d Datei(en) nach %s', array_sum($perRoot), $target));
    }

    private function freeName(string $base): string
    {
        $path = $this->getArchiveDir().'/'.$base.'.tar.gz';
        for ($i = 2; file_exists($path); ++$i) {
            $path = $this->getArchiveDir().'/'.$base.'_'.$i.'.tar.gz';
        }

        return $path;
    }
}
