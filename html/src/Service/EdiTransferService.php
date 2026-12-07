<?php

namespace App\Service;

use App\Entity\EdiConnection;
use App\Entity\EdiDirectory;
use App\Entity\TransferLog;
use App\Enum\Direction;
use App\Enum\RemoteAfterDownload;
use App\Enum\TransferStatus;
use Doctrine\ORM\EntityManagerInterface;
use phpseclib3\Net\SFTP;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Führt den Datenaustausch einer EDI-Verbindung aus:
 *  - Eingehend: Dateien vom Server laden -> lokales Verzeichnis, Kopie in "save",
 *    danach auf dem Server löschen bzw. in "save" verschieben.
 *  - Ausgehend: Dateien aus dem lokalen Verzeichnis hochladen, danach lokal nach "save" verschieben.
 */
class EdiTransferService
{
    private const REMOTE_TYPE_REGULAR = 1;

    private Filesystem $fs;

    public function __construct(
        private readonly SftpConnector $connector,
        private readonly LocalStorage $storage,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $ediLogger,
        #[Autowire('%env(int:EDI_MIN_FILE_AGE)%')] private readonly int $minFileAge = 5,
    ) {
        $this->fs = new Filesystem();
    }

    public function process(EdiConnection $connection): TransferResult
    {
        $result = new TransferResult();
        $sftp = null;

        try {
            // Lokale Verzeichnisse legt jeder Eintrag selbst an (siehe ensureLocalDirectory),
            // damit ein Fehler bei einem Verzeichnis nicht den ganzen Lauf abbricht.
            [$sftp, $fingerprint] = $this->connector->connect($connection);
            if (null === $connection->getHostKeyFingerprint()) {
                $connection->setHostKeyFingerprint($fingerprint);
                $this->log($connection, TransferStatus::Success, null, null, null, 'Host-Key übernommen: '.$fingerprint);
            }

            foreach ($connection->getDirectories() as $directory) {
                try {
                    match ($directory->getDirection()) {
                        Direction::Inbound => $this->download($sftp, $directory, $result),
                        Direction::Outbound => $this->upload($sftp, $directory, $result),
                    };
                } catch (\Throwable $e) {
                    $msg = sprintf('%s (%s): %s', $directory->getFullRemotePath(), $directory->getDirection()->label(), $e->getMessage());
                    $result->errors[] = $msg;
                    $this->log($connection, TransferStatus::Error, $directory->getDirection(), null, null, $msg);
                }
            }

            // Debug-Protokoll (pro Verbindung einschaltbar): auch Läufe ohne Dateiübertragung eintragen
            if ($connection->isDebugLog() && $result->isSuccess() && 0 === $result->downloaded + $result->uploaded) {
                $message = 'Verbindung erfolgreich, keine Dateien zu übertragen';
                if ($result->skipped > 0) {
                    $message .= sprintf(' (%d übersprungen)', $result->skipped);
                }
                $this->log($connection, TransferStatus::Run, null, null, null, $message);
            }
        } catch (\Throwable $e) {
            $result->errors[] = $e->getMessage();
            $this->log($connection, TransferStatus::Error, null, null, null, $e->getMessage());
        } finally {
            $sftp?->disconnect();
        }

        $connection->markRun($result->isSuccess() ? 'success' : 'error', $result->summary());
        $this->em->flush();

        $this->ediLogger->info(sprintf('[%s] %s', $connection->getName(), $result->summary()));

        return $result;
    }

    /** Verbindung testen und Verzeichnisse prüfen, ohne Dateien zu übertragen. */
    public function test(EdiConnection $connection): string
    {
        [$sftp, $fingerprint] = $this->connector->connect($connection);
        $lines = ['Anmeldung erfolgreich. Host-Key: '.$fingerprint];
        try {
            foreach ($connection->getDirectories() as $directory) {
                try {
                    $localDir = $this->storage->getDirectoryPath($directory);
                    $lines[] = $this->storage->ensureDirectory($directory)
                        ? sprintf('✓ lokal %s (wurde angelegt)', $this->relative($localDir))
                        : sprintf('✓ lokal %s', $this->relative($localDir));
                } catch (\Throwable $e) {
                    $lines[] = sprintf('✗ lokal %s: %s', $directory->getLocalPath(), $e->getMessage());
                }

                $path = $directory->getFullRemotePath();
                try {
                    $created = $this->ensureRemoteDirectory($sftp, $path);
                } catch (\RuntimeException $e) {
                    $lines[] = '✗ '.$e->getMessage();
                    continue;
                }
                $list = $sftp->nlist($path);
                $lines[] = false === $list
                    ? '✗ '.$this->describeListError($sftp, $path)
                    : ($created
                        ? sprintf('✓ %s (wurde angelegt)', $path)
                        : sprintf('✓ %s (%d Einträge)', $path, \count(array_diff($list, ['.', '..']))));
            }
        } finally {
            $sftp->disconnect();
        }

        return implode("\n", $lines);
    }

    private function download(SFTP $sftp, EdiDirectory $directory, TransferResult $result): void
    {
        $connection = $directory->getConnection();
        $remoteDir = $directory->getFullRemotePath();
        $localDir = $this->ensureLocalDirectory($directory);

        if ($this->ensureRemoteDirectory($sftp, $remoteDir)) {
            $this->log($connection, TransferStatus::Success, Direction::Inbound, null, null, sprintf('Remote-Verzeichnis %s angelegt', $remoteDir));
        }

        $entries = $sftp->rawlist($remoteDir);
        if (false === $entries) {
            throw new \RuntimeException($this->describeListError($sftp, $remoteDir));
        }
        ksort($entries);

        foreach ($entries as $name => $attrs) {
            $name = (string) $name;
            if (($attrs['type'] ?? null) !== self::REMOTE_TYPE_REGULAR
                || str_starts_with($name, '.')
                || str_ends_with($name, '.part')
                || !fnmatch($directory->getFilePattern(), $name)) {
                continue;
            }

            $remoteFile = $this->remoteJoin($remoteDir, $name);
            $tmpFile = $localDir.'/.'.LocalStorage::sanitizeFileName($name).'.'.bin2hex(random_bytes(4)).'.part';

            try {
                // Übertragung immer unter dem Originalnamen. Liegt die Datei lokal schon:
                //  - "Dateien überschreiben" an: wird ersetzt
                //  - aus: wird übersprungen, bleibt auf dem Server und wird beim nächsten Lauf erneut versucht
                $target = $localDir.'/'.LocalStorage::sanitizeFileName($name);
                $overwritten = file_exists($target);
                if ($overwritten && !$directory->isOverwriteExisting()) {
                    $this->log($connection, TransferStatus::Skipped, Direction::Inbound, $name, null,
                        sprintf('%s übersprungen: Datei existiert bereits lokal (%s), Überschreiben ist deaktiviert – bleibt auf dem Server', $remoteFile, $this->relative($target)));
                    ++$result->skipped;
                    continue;
                }

                if (!$sftp->get($remoteFile, $tmpFile)) {
                    throw new \RuntimeException('Download fehlgeschlagen');
                }
                clearstatcache(true, $tmpFile);
                $expectedSize = $attrs['size'] ?? null;
                if (null !== $expectedSize && filesize($tmpFile) !== (int) $expectedSize) {
                    throw new \RuntimeException(sprintf('Dateigröße stimmt nicht (%d statt %d Bytes)', filesize($tmpFile), $expectedSize));
                }

                // Datei unter Originalnamen bereitstellen (ohne Überschreiben-Option wirft rename, falls sie
                // inzwischen doch existiert), danach Archivkopie mit Zeitstempel in save
                $this->fs->rename($tmpFile, $target, $directory->isOverwriteExisting());
                $savedCopy = $this->storage->copyToSave($directory, $target, $name);

                // Erst nach erfolgreicher lokaler Ablage auf dem Server aufräumen
                $this->cleanupRemote($sftp, $directory, $remoteDir, $name);

                ++$result->downloaded;
                $this->log($connection, TransferStatus::Success, Direction::Inbound, $name, (int) filesize($target),
                    sprintf('%s → %s%s (Kopie: %s)', $remoteFile, $this->relative($target), $overwritten ? ' (überschrieben)' : '', $this->relative($savedCopy)));
            } catch (\Throwable $e) {
                $this->fs->remove($tmpFile);
                $msg = sprintf('%s: %s', $remoteFile, $e->getMessage());
                $result->errors[] = $msg;
                $this->log($connection, TransferStatus::Error, Direction::Inbound, $name, null, $msg);
            }
        }
    }

    private function upload(SFTP $sftp, EdiDirectory $directory, TransferResult $result): void
    {
        $connection = $directory->getConnection();
        $remoteDir = $directory->getFullRemotePath();
        $this->ensureLocalDirectory($directory);

        if ($this->ensureRemoteDirectory($sftp, $remoteDir)) {
            $this->log($connection, TransferStatus::Success, Direction::Outbound, null, null, sprintf('Remote-Verzeichnis %s angelegt', $remoteDir));
        }

        foreach ($this->storage->listOutgoingFiles($directory, $this->minFileAge) as $localFile) {
            $name = basename($localFile);
            $remoteFile = $this->remoteJoin($remoteDir, $name);
            $remoteTmp = $directory->isUploadWithTempName() ? $remoteFile.'.part' : $remoteFile;
            $size = (int) filesize($localFile);

            try {
                $overwritten = $sftp->file_exists($remoteFile);
                if ($overwritten && !$directory->isOverwriteExisting()) {
                    $this->log($connection, TransferStatus::Skipped, Direction::Outbound, $name, $size,
                        sprintf('%s übersprungen: %s existiert bereits auf dem Server, Überschreiben ist deaktiviert – bleibt lokal liegen', $name, $remoteFile));
                    ++$result->skipped;
                    continue;
                }
                if (!$sftp->put($remoteTmp, $localFile, SFTP::SOURCE_LOCAL_FILE)) {
                    throw new \RuntimeException('Upload fehlgeschlagen');
                }
                $sftp->clearStatCache();
                $remoteSize = $sftp->filesize($remoteTmp);
                if (false !== $remoteSize && (int) $remoteSize !== $size) {
                    $sftp->delete($remoteTmp);
                    throw new \RuntimeException(sprintf('Dateigröße auf dem Server stimmt nicht (%d statt %d Bytes)', $remoteSize, $size));
                }
                if ($remoteTmp !== $remoteFile) {
                    // SFTP-rename überschreibt je nach Server nicht: vorhandene Datei erst nach erfolgreichem
                    // Upload der .part-Datei entfernen, damit das Ziel möglichst kurz fehlt
                    $sftp->clearStatCache();
                    if ($sftp->file_exists($remoteFile) && !$sftp->delete($remoteFile, false)) {
                        throw new \RuntimeException(sprintf('Vorhandene Datei %s konnte nicht ersetzt werden (Löschen fehlgeschlagen)', $remoteFile));
                    }
                }
                if ($remoteTmp !== $remoteFile && !$sftp->rename($remoteTmp, $remoteFile)) {
                    throw new \RuntimeException(sprintf('Umbenennen von %s nach %s fehlgeschlagen', $remoteTmp, $remoteFile));
                }

                $saved = $this->storage->moveToSave($directory, $localFile);

                ++$result->uploaded;
                $this->log($connection, TransferStatus::Success, Direction::Outbound, $name, $size,
                    sprintf('%s → %s%s (gesichert: %s)', $this->relative($localFile), $remoteFile, $overwritten ? ' (überschrieben)' : '', $this->relative($saved)));
            } catch (\Throwable $e) {
                $msg = sprintf('%s: %s', $name, $e->getMessage());
                $result->errors[] = $msg;
                $this->log($connection, TransferStatus::Error, Direction::Outbound, $name, $size, $msg);
            }
        }
    }

    private function cleanupRemote(SFTP $sftp, EdiDirectory $directory, string $remoteDir, string $name): void
    {
        $remoteFile = $this->remoteJoin($remoteDir, $name);

        if (RemoteAfterDownload::Delete === $directory->getRemoteAfterDownload()) {
            if (!$sftp->delete($remoteFile, false)) {
                throw new \RuntimeException('Datei wurde geladen, konnte auf dem Server aber nicht gelöscht werden');
            }

            return;
        }

        $saveDir = $this->remoteJoin($remoteDir, LocalStorage::SAVE_DIR);
        if (!$sftp->is_dir($saveDir) && !$sftp->mkdir($saveDir)) {
            throw new \RuntimeException(sprintf('Remote-Verzeichnis %s konnte nicht angelegt werden', $saveDir));
        }
        // Zeitstempel als Suffix, bei Kollision zusätzlich _1, _2, …
        $stamped = LocalStorage::withSuffix($name, '_'.(new \DateTimeImmutable())->format('Ymd_His'));
        $target = $this->remoteJoin($saveDir, $stamped);
        for ($i = 1; $sftp->file_exists($target); ++$i) {
            $target = $this->remoteJoin($saveDir, LocalStorage::withSuffix($stamped, '_'.$i));
        }
        if (!$sftp->rename($remoteFile, $target)) {
            throw new \RuntimeException(sprintf('Datei wurde geladen, konnte auf dem Server aber nicht nach %s verschoben werden', $target));
        }
    }

    /** Legt das lokale Verzeichnis (inkl. "save") an, falls es fehlt, und liefert seinen Pfad. */
    private function ensureLocalDirectory(EdiDirectory $directory): string
    {
        $localDir = $this->storage->getDirectoryPath($directory);
        try {
            if ($this->storage->ensureDirectory($directory)) {
                $this->log($directory->getConnection(), TransferStatus::Success, $directory->getDirection(), null, null,
                    sprintf('Lokales Verzeichnis %s angelegt', $this->relative($localDir)));
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf('Lokales Verzeichnis "%s" konnte nicht angelegt werden: %s', $this->relative($localDir), $e->getMessage()), 0, $e);
        }

        return $localDir;
    }

    /**
     * Legt das Remote-Verzeichnis (inkl. fehlender Elternverzeichnisse) an, falls es noch nicht existiert.
     *
     * @return bool true, wenn das Verzeichnis neu angelegt wurde
     */
    private function ensureRemoteDirectory(SFTP $sftp, string $remoteDir): bool
    {
        $sftp->clearStatCache();
        if ($sftp->is_dir($remoteDir)) {
            return false;
        }
        if ($sftp->file_exists($remoteDir)) {
            throw new \RuntimeException(sprintf('"%s" ist auf dem Server kein Verzeichnis.', $remoteDir));
        }
        if (!$sftp->mkdir($remoteDir, -1, true)) {
            $error = $sftp->getLastSFTPError();
            throw new \RuntimeException(sprintf('Remote-Verzeichnis "%s" existiert nicht und konnte nicht angelegt werden%s.',
                $remoteDir, '' !== $error ? ' ('.$error.')' : ''));
        }
        $sftp->clearStatCache();

        return true;
    }

    /** Liefert eine verständliche Meldung, warum ein Remote-Verzeichnis nicht gelistet werden konnte. */
    private function describeListError(SFTP $sftp, string $remoteDir): string
    {
        $sftpError = $sftp->getLastSFTPError();
        $sftp->clearStatCache();

        if (!$sftp->file_exists($remoteDir)) {
            return sprintf('Remote-Verzeichnis "%s" existiert nicht.', $remoteDir);
        }
        if (!$sftp->is_dir($remoteDir)) {
            return sprintf('"%s" ist auf dem Server kein Verzeichnis.', $remoteDir);
        }

        return sprintf('Remote-Verzeichnis "%s" kann nicht gelesen werden%s.', $remoteDir,
            '' !== $sftpError ? ' ('.$sftpError.')' : ' (keine Berechtigung?)');
    }

    private function remoteJoin(string $dir, string $name): string
    {
        return ('/' === $dir ? '' : rtrim($dir, '/')).'/'.$name;
    }

    private function relative(string $path): string
    {
        // Canonicalize vereinheitlicht \ und / (Windows), sonst greift der Präfixvergleich nicht
        $base = Path::canonicalize($this->storage->getDataDir());
        $path = Path::canonicalize($path);

        return Path::isBasePath($base, $path) ? Path::makeRelative($path, $base) : $path;
    }

    private function log(EdiConnection $connection, TransferStatus $status, ?Direction $direction, ?string $file, ?int $size, ?string $message): void
    {
        $this->em->persist(new TransferLog($connection, $status, $direction, $file, $size, $message));
        $this->em->flush();

        $level = TransferStatus::Error === $status ? 'error' : 'info';
        $this->ediLogger->log($level, sprintf('[%s] %s', $connection->getName(), $message ?? $file));
    }
}
