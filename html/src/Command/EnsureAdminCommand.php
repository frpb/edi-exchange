<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Legt den ersten Admin an, solange noch kein Benutzer existiert.
 * Wird beim Start des Web-Containers automatisch ausgeführt. Benutzername und Passwort-Hash
 * kommen aus ADMIN_USER / ADMIN_PASSWORD_HASH (im Docker-Stack vom init-Container erzeugt).
 */
#[AsCommand(name: 'app:user:ensure-admin', description: 'Legt den ersten Admin an, falls noch kein Benutzer existiert.')]
final class EnsureAdminCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
        #[Autowire('%env(default::ADMIN_USER)%')] private readonly ?string $adminUser,
        #[Autowire('%env(default::ADMIN_PASSWORD_HASH)%')] private readonly ?string $adminPasswordHash,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->users->count([]) > 0) {
            $io->writeln('Benutzer vorhanden – nichts zu tun.');

            return Command::SUCCESS;
        }

        if (!$this->adminUser || !$this->adminPasswordHash) {
            $io->error('ADMIN_USER oder ADMIN_PASSWORD_HASH fehlt – erster Admin kann nicht angelegt werden. Alternativ: app:user:create');

            return Command::FAILURE;
        }

        $user = new User($this->adminUser, ['ROLE_ADMIN']);
        $user->setPassword($this->adminPasswordHash);
        $this->em->persist($user);
        $this->em->flush();

        $io->success(sprintf('Erster Admin "%s" angelegt.', $this->adminUser));

        return Command::SUCCESS;
    }
}
