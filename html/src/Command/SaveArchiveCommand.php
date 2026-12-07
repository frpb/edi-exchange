<?php

namespace App\Command;

use App\Service\SaveArchiver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * save-Ordner von Hand archivieren (läuft sonst automatisch einmal im Monat):
 *   docker exec -it edi-worker php bin/console app:save:archive --dry-run
 *   docker exec -it edi-worker php bin/console app:save:archive
 */
#[AsCommand(name: 'app:save:archive', description: 'Packt alte Dateien aus allen save-Ordnern in ein tar.gz-Archiv und löscht sie dort.')]
final class SaveArchiveCommand extends Command
{
    public function __construct(private readonly SaveArchiver $archiver)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Dateien älter als X Tage (Standard: EDI_SAVE_ARCHIVE_DAYS)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur anzeigen, was archiviert würde');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = null !== $input->getOption('days') ? (int) $input->getOption('days') : $this->archiver->getDays();
        if ($days <= 0) {
            $io->warning('Archivierung ist ausgeschaltet (EDI_SAVE_ARCHIVE_DAYS=0). Mit --days=30 trotzdem ausführen.');

            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            $p = $this->archiver->preview($days);
            if (0 === $p['count']) {
                $io->success(sprintf('Keine Dateien älter als %d Tage – nichts zu tun.', $days));

                return Command::SUCCESS;
            }
            $io->text(sprintf('%d Datei(en), %s, vom %s bis %s würden archiviert nach %s',
                $p['count'], $this->size($p['bytes']), $p['from']->format('d.m.Y'), $p['to']->format('d.m.Y'), $this->archiver->getArchiveDir()));
            $io->listing($p['examples']);
            if ($p['count'] > \count($p['examples'])) {
                $io->text('…');
            }

            return Command::SUCCESS;
        }

        $result = $this->archiver->archive($days);
        if (0 === $result['count']) {
            $io->success(sprintf('Keine Dateien älter als %d Tage – nichts zu tun.', $days));
        } else {
            $io->success(sprintf('%d Datei(en) (%s) vom %s bis %s archiviert: %s', $result['count'], $this->size($result['bytes']),
                $result['from']->format('d.m.Y'), $result['to']->format('d.m.Y'), $result['archive']));
            if ($result['notDeleted'] > 0) {
                $io->warning(sprintf('%d Datei(en) konnten nach dem Archivieren nicht gelöscht werden (Schreibrechte prüfen, Details in var/log/edi.log).', $result['notDeleted']));

                return Command::FAILURE;
            }
        }

        return Command::SUCCESS;
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576 ? sprintf('%.1f MB', $bytes / 1048576) : sprintf('%.1f KB', $bytes / 1024);
    }
}
