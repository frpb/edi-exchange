<?php

namespace App\Twig;

use App\Service\DiskUsage;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Darstellungshilfen fürs Frontend.
 */
final class AppExtension extends AbstractExtension
{
    public function __construct(private readonly DiskUsage $diskUsage)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('disk_usage', $this->diskUsage->volumes(...)),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('ago', $this->ago(...)),
            new TwigFilter('filesize', $this->fileSize(...)),
        ];
    }

    /** Relative Zeitangabe, z. B. "vor 3 Min." */
    public function ago(?\DateTimeInterface $date): string
    {
        if (null === $date) {
            return '–';
        }
        $seconds = time() - $date->getTimestamp();

        return match (true) {
            $seconds < 0 => 'gerade eben',
            $seconds < 45 => 'gerade eben',
            $seconds < 3600 => sprintf('vor %d Min.', max(1, (int) round($seconds / 60))),
            $seconds < 86400 => sprintf('vor %d Std.', (int) floor($seconds / 3600)),
            $seconds < 172800 => 'gestern, '.$date->format('H:i'),
            default => $date->format('d.m.Y H:i'),
        };
    }

    /** Menschenlesbare Dateigröße, z. B. "1,2 MB" */
    public function fileSize(?int $bytes): string
    {
        if (null === $bytes) {
            return '';
        }
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        $i = 0;
        while ($value >= 1024 && $i < \count($units) - 1) {
            $value /= 1024;
            ++$i;
        }

        return number_format($value, $value < 10 ? 1 : 0, ',', '.').' '.$units[$i];
    }
}
