<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Benutzer anlegen bzw. Passwort setzen – z. B. wenn das Passwort vergessen wurde:
 *   docker exec -it edi-web php bin/console app:user:password admin
 */
#[AsCommand(name: 'app:user:password', description: 'Setzt das Passwort eines Benutzers (legt ihn mit --create neu an).')]
final class UserPasswordCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('username', InputArgument::REQUIRED, 'Benutzername')
            ->addOption('create', null, InputOption::VALUE_NONE, 'Benutzer neu anlegen, falls er nicht existiert')
            ->addOption('password', 'p', InputOption::VALUE_REQUIRED, 'Neues Passwort (sonst interaktive Abfrage)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $username = (string) $input->getArgument('username');
        $user = $this->users->findOneBy(['username' => $username]);

        if (null === $user) {
            if (!$input->getOption('create')) {
                $io->error(sprintf('Benutzer "%s" existiert nicht (zum Anlegen --create verwenden).', $username));

                return Command::FAILURE;
            }
            $user = new User($username, ['ROLE_ADMIN']);
            $this->em->persist($user);
        }

        $password = $input->getOption('password') ?? $io->askHidden('Neues Passwort', function (?string $v) {
            if (null === $v || \strlen($v) < 8) {
                throw new \RuntimeException('Mindestens 8 Zeichen.');
            }

            return $v;
        });
        if (\strlen((string) $password) < 8) {
            $io->error('Das Passwort muss mindestens 8 Zeichen lang sein.');

            return Command::FAILURE;
        }

        $user->setPassword($this->hasher->hashPassword($user, (string) $password));
        $this->em->flush();
        $io->success(sprintf('Passwort für "%s" gesetzt.', $username));

        return Command::SUCCESS;
    }
}
