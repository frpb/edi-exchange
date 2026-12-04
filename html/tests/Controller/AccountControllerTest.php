<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\DatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Bundle\FrameworkBundle\Console\Application;

class AccountControllerTest extends WebTestCase
{
    use DatabaseTrait;

    public function testLoginAndChangePassword(): void
    {
        $client = static::createClient([], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/login']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        self::createUser($em, 'admin', 'altes-passwort');

        // Login über das Formular
        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form(['_username' => 'admin', '_password' => 'altes-passwort']));
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertResponseIsSuccessful();

        // Falsches aktuelles Passwort
        $crawler = $client->request('GET', '/account/password');
        $client->submit($crawler->selectButton('Passwort speichern')->form([
            'change_password[currentPassword]' => 'falsch',
            'change_password[newPassword][first]' => 'neues-passwort-123',
            'change_password[newPassword][second]' => 'neues-passwort-123',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Das aktuelle Passwort ist falsch.');

        // Zu kurz / nicht gleich
        $crawler = $client->request('GET', '/account/password');
        $client->submit($crawler->selectButton('Passwort speichern')->form([
            'change_password[currentPassword]' => 'altes-passwort',
            'change_password[newPassword][first]' => 'kurz',
            'change_password[newPassword][second]' => 'anders',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'stimmen nicht überein');

        // Erfolgreich ändern
        $crawler = $client->request('GET', '/account/password');
        $client->submit($crawler->selectButton('Passwort speichern')->form([
            'change_password[currentPassword]' => 'altes-passwort',
            'change_password[newPassword][first]' => 'neues-passwort-123',
            'change_password[newPassword][second]' => 'neues-passwort-123',
        ]));
        self::assertResponseRedirects('/account/password');
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Dein Passwort wurde geändert.');

        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $hasher = static::getContainer()->get('security.user_password_hasher');
        self::assertTrue($hasher->isPasswordValid($user, 'neues-passwort-123'));
        self::assertFalse($hasher->isPasswordValid($user, 'altes-passwort'));
        self::assertNotNull($user->getPasswordChangedAt());
    }

    public function testEnsureAdminCreatesFirstUserOnlyOnce(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:user:ensure-admin'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertSame(1, $em->getRepository(User::class)->count([]));

        $tester->execute([]);
        self::assertStringContainsString('nichts zu tun', $tester->getDisplay());
        self::assertSame(1, $em->getRepository(User::class)->count([]));
    }
}
