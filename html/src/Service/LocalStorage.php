<?php

namespace App\Service;

use App\Entity\EdiConnection;
use App\Entity\EdiDirectory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Lokale Verzeichnisstruktur:
 *
 *   EDI_DATA_DIR/
 *     <rootDirectory der Verbindung>/
 *       <localPath des Verzeichnisses>/        <- hier liegen ein-/ausgehende Dateien
 *         save/                                <- erfolgreich übertragene Dateien
 */
final class LocalStorage
{
    public const SAVE_DIR = 'save';

    private Filesystem $fs;

    public function __construct(
        #[Autowire('%env(resolve:EDI_DATA_DIR)%')] private readonly string $dataDir,
    ) {
        $this->fs = new Filesystem();
    }

    public function getDataDir(): string
    {
        return rtrim($this->dataDir, '/');
    }

    public function getConnectionRoot(EdiConnection $connection): string
    {
        $root = $connection->getRootDirectory();
        if ('' === $root || str_contains($root, '/') || str_contains($root, '..')) {
            throw new \RuntimeException(sprintf('Ungültiges Root-Verzeichnis "%s".', $root));
        }

        return $this->getDataDir().'/'.$root;
    }

    public function getDirectoryPath(EdiDirectory $directory): string
    {
        $root = $this->getConnectionRoot($directory->getConnection());
        $path = Path::canonicalize($root.'/'.$directory->getLocalPath());

        if (!Path::isBasePath($root, $path) || $path === $root) {
            throw new \RuntimeException(sprintf('Lokaler Pfad "%s" liegt außerhalb des Root-Verzeichnisses.', $directory->getLocalPath()));
        }

        return $path;
    }

    public function getSavePath(EdiDirectory $directory): string
    {
        return $this->getDirectoryPath($directory).'/'.self::SAVE_DIR;
    }

    /** Legt Root-, Arbeits- und save-Verzeichnisse einer Verbindung an. */
    public function ensureStructure(EdiConnection $connection): void
    {
        $this->fs->mkdir($this->getConnectionRoot($connection), 0775);
        foreach ($connection->getDirectories() as $directory) {
            $this->ensureDirectory($directory);
        }
    }

    /**
     * Legt das lokale Verzeichnis eines Eintrags samt "save" an, falls es fehlt.
     *
     * @return bool true, wenn das Verzeichnis neu angelegt wurde
     */
    public function ensureDirectory(EdiDirectory $directory): bool
    {
        $created = !is_dir($this->getDirectoryPath($directory));
        $this->fs->mkdir($this->getSavePath($directory), 0775);

        return $created;
    }

    /**
     * Liefert die zu sendenden Dateien eines ausgehenden Verzeichnisses (nur reguläre Dateien,
     * keine versteckten/temporären Dateien, Mindestalter gegen halb geschriebene Dateien).
     *
     * @return list<string> absolute Pfade, alphabetisch sortiert
     */
    public function listOutgoingFiles(EdiDirectory $directory, int $minAgeSeconds): array
    {
        $dir = $this->getDirectoryPath($directory);
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $threshold = time() - $minAgeSeconds;
        foreach (new \DirectoryIterator($dir) as $item) {
            if ($item->isDot() || !$item->isFile() || $item->isLink()) {
                continue;
            }
            $name = $item->getFilename();
            if (str_starts_with($name, '.') || str_ends_with($name, '.part')) {
                continue;
            }
            if (!fnmatch($directory->getFilePattern(), $name)) {
                continue;
            }
            if ($item->getMTime() > $threshold) {
                continue;
            }
            $files[] = $item->getPathname();
        }
        sort($files);

        return $files;
    }

    /** Verschiebt eine Datei mit Zeitstempel-Suffix in das save-Verzeichnis; liefert den Zielpfad. */
    public function moveToSave(EdiDirectory $directory, string $file): string
    {
        $target = $this->savePathFor($directory, basename($file));
        $this->fs->rename($file, $target);

        return $target;
    }

    /** Kopiert eine Datei (optional unter anderem Namen) mit Zeitstempel-Suffix in das save-Verzeichnis; liefert den Zielpfad. */
    public function copyToSave(EdiDirectory $directory, string $file, ?string $fileName = null): string
    {
        $target = $this->savePathFor($directory, $fileName ?? basename($file));
        $this->fs->copy($file, $target, true);

        return $target;
    }

    /** Freier Zielpfad im save-Verzeichnis: Dateiname mit Zeitstempel, bei Kollision zusätzlich _1, _2, … */
    private function savePathFor(EdiDirectory $directory, string $fileName): string
    {
        $dir = $this->getSavePath($directory);
        $this->fs->mkdir($dir, 0775);

        $stamped = self::withSuffix(self::sanitizeFileName($fileName), '_'.(new \DateTimeImmutable())->format('Ymd_His'));
        $candidate = $dir.'/'.$stamped;
        for ($i = 1; file_exists($candidate); ++$i) {
            $candidate = $dir.'/'.self::withSuffix($stamped, '_'.$i);
        }

        return $candidate;
    }

    /** Hängt einen Suffix hinten an den kompletten Dateinamen (nach der Endung): "a.edi" + "_x" -> "a.edi_x". */
    public static function withSuffix(string $fileName, string $suffix): string
    {
        return $fileName.$suffix;
    }

    /** Entfernt Pfadbestandteile aus Dateinamen, die vom Server kommen. */
    public static function sanitizeFileName(string $name): string
    {
        $name = str_replace(['/', '\\', "\0"], '_', $name);
        if ('' === $name || '.' === $name || '..' === $name) {
            throw new \RuntimeException(sprintf('Ungültiger Dateiname "%s".', $name));
        }

        return $name;
    }
}
