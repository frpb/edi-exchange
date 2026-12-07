<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Belegung des EDI-Laufwerks für die Anzeige im Menü.
 *
 * Liegen Produktivdaten und Archiv auf demselben Dateisystem (Normalfall: ein gemeinsamer Mount),
 * wird nur ein Eintrag geliefert, sonst je einer.
 */
final class DiskUsage
{
    public const WARN_PERCENT = 80;
    public const CRITICAL_PERCENT = 90;

    /** @var list<array{label: string, path: string, total: int, free: int, used: int, percent: int, level: string}>|null */
    private ?array $volumes = null;

    public function __construct(
        private readonly LocalStorage $storage,
        #[Autowire('%env(resolve:EDI_ARCHIVE_DIR)%')] private readonly string $archiveDir,
    ) {
    }

    /**
     * @return list<array{label: string, path: string, total: int, free: int, used: int, percent: int, level: string}>
     */
    public function volumes(): array
    {
        if (null !== $this->volumes) {
            return $this->volumes;
        }

        $prod = $this->measure('EDI-Laufwerk', $this->storage->getDataDir());
        $archive = $this->measure('Archiv', rtrim($this->archiveDir, '/'));

        if (null !== $prod && null !== $archive && !$this->sameFilesystem($prod['path'], $archive['path'])) {
            $prod['label'] = 'Produktiv';

            return $this->volumes = [$prod, $archive];
        }

        return $this->volumes = array_values(array_filter([$prod ?? $archive]));
    }

    /**
     * @return array{label: string, path: string, total: int, free: int, used: int, percent: int, level: string}|null
     */
    private function measure(string $label, string $path): ?array
    {
        if ('' === $path || !is_dir($path)) {
            return null;
        }
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if (false === $total || false === $free || $total <= 0) {
            return null;
        }
        $total = (int) $total;
        $free = (int) $free;
        $used = max(0, $total - $free);
        $percent = (int) min(100, round($used * 100 / $total));

        return [
            'label' => $label,
            'path' => $path,
            'total' => $total,
            'free' => $free,
            'used' => $used,
            'percent' => $percent,
            'level' => match (true) {
                $percent >= self::CRITICAL_PERCENT => 'critical',
                $percent >= self::WARN_PERCENT => 'warn',
                default => 'ok',
            },
        ];
    }

    private function sameFilesystem(string $a, string $b): bool
    {
        $sa = @stat($a);
        $sb = @stat($b);

        return false !== $sa && false !== $sb && $sa['dev'] === $sb['dev'];
    }
}
