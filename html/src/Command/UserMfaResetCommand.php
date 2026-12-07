<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Security\MfaSetup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Zwei-Faktor-Anmeldung eines Benutzers zurücksetzen – z. B. wenn das Handy verloren ging
 * und keine Backup-Codes mehr vorhanden sind:
 *   docker exec -it edi-web php bin/console app:user:mfa-reset admin
 * Übersicht, wer MFA eingerichtet hat:
 *   docker exec -it edi-web php bin/console app:user:mfa-reset --list
 */
#[AsCommand(name: 'app:user:mfa-reset', description: 'Schaltet die Zwei-Faktor-Anmeldung (MFA) eines Benutzers aus.')]
final class UserMfaResetCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly MfaSetup $mfa,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('username', InputArgument::OPTIONAL, 'Benutzername')
            ->addOption('list', 'l', InputOption::VALUE_NONE, 'MFA-Status aller Benutzer anzeigen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('list')) {
            $rows = [];
            foreach ($this->users->findBy([], ['username' => 'ASC']) as $user) {
                $rows[] = [
                    $user->getUserIdentifier(),
                    $user->isMfaEnabled() ? 'aktiv' : '-',
                    $user->getMfaEnabledAt()?->format('d.m.Y H:i') ?? '',
                    $user->isMfaEnabled() ? (string) $user->countBackupCodes() : '',
                ];
            }
            $io->table(['Benutzer', 'MFA', 'seit', 'Backup-Codes übrig'], $rows);

            return Command::SUCCESS;
        }

        $username = (string) $input->getArgument('username');
        if ('' === $username) {
            $io->error('Bitte einen Benutzernamen angeben (oder --list).');

            return Command::INVALID;
        }
        $user = $this->users->findOneBy(['username' => $username]);
        if (null === $user) {
            $io->error(sprintf('Benutzer "%s" existiert nicht.', $username));

            return Command::FAILURE;
        }
        if (!$user->isMfaEnabled()) {
            $io->note(sprintf('Für "%s" ist keine Zwei-Faktor-Anmeldung eingerichtet.', $username));

            return Command::SUCCESS;
        }

        $this->mfa->disable($user);
        $io->success(sprintf('Zwei-Faktor-Anmeldung für "%s" ausgeschaltet. Der Benutzer kann sich jetzt nur mit Passwort anmelden und MFA neu einrichten.', $username));

        return Command::SUCCESS;
    }
}
