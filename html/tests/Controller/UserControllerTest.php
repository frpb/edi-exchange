<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\DatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class UserControllerTest extends WebTestCase
{
    use DatabaseTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $me;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ORIGIN' => 'http://localhost']);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($this->em);
        $this->me = self::createUser($this->em);
        $this->client->loginUser($this->me);
    }

    public function testCreateUserAndLogin(): void
    {
        $crawler = $this->client->request('GET', '/users');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'admin');

        $crawler = $this->client->request('GET', '/users/new');
        $form = $crawler->selectButton('Benutzer anlegen')->form();

        // Validierung: zu kurz, ungültiger Name
        $this->client->submit($form, [
            'user[username]' => 'max mustermann',
            'user[plainPassword][first]' => 'kurz',
            'user[plainPassword][second]' => 'kurz',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Erlaubt sind Buchstaben');
        self::assertSelectorTextContains('body', 'mindestens 10 Zeichen');

        // Doppelter Name
        $this->client->submit($form, [
            'user[username]' => 'admin',
            'user[plainPassword][first]' => 'passwort-12345',
            'user[plainPassword][second]' => 'passwort-12345',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'bereits vergeben');

        $this->client->submit($form, [
            'user[username]' => 'max',
            'user[admin]' => '0',
            'user[plainPassword][first]' => 'passwort-12345',
            'user[plainPassword][second]' => 'passwort-12345',
        ]);
        self::assertResponseRedirects('/users');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Benutzer „max“ wurde angelegt.');

        $this->em->clear();
        $max = $this->em->getRepository(User::class)->findOneBy(['username' => 'max']);
        self::assertNotNull($max);
        self::assertFalse($max->isAdmin());
        self::assertSame(['ROLE_USER'], $max->getRoles());

        // Neuer Benutzer kann sich anmelden
        $this->client->request('POST', '/logout');
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form')->form(['_username' => 'max', '_password' => 'passwort-12345']));
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.app-sidebar-footer', 'max');
    }

    public function testSetPasswordResetMfaAndDelete(): void
    {
        $other = self::createUser($this->em, 'erika', 'altes-passwort');
        $other->setAdmin(false);
        $other->enableTotp('v1:dummy', 'JBSWY3DPEHPK3PXP');
        $this->em->flush();
        $id = $other->getId();

        // Bearbeiten: zum Administrator machen und Passwort setzen
        $crawler = $this->client->request('GET', '/users/'.$id.'/edit');
        $this->client->submit($crawler->selectButton('Speichern')->form([
            'user[admin]' => '1',
            'user[plainPassword][first]' => 'neues-passwort-1',
            'user[plainPassword][second]' => 'neues-passwort-1',
        ]));
        self::assertResponseRedirects('/users');

        // Nur Berechtigung ändern, Passwort leer lassen -> Passwort bleibt
        $crawler = $this->client->request('GET', '/users/'.$id.'/edit');
        $this->client->submit($crawler->selectButton('Speichern')->form(['user[admin]' => '1']));
        self::assertResponseRedirects('/users');

        // MFA zurücksetzen (mit gültigem Token aus der Liste)
        $crawler = $this->client->request('GET', '/users');
        $this->client->submit($crawler->filter('form[action="/users/'.$id.'/mfa-reset"]')->form());
        self::assertResponseRedirects('/users');

        $this->em->clear();
        $other = $this->em->find(User::class, $id);
        self::assertFalse($other->isMfaEnabled());
        self::assertTrue($other->isAdmin());
        self::assertTrue(static::getContainer()->get('security.user_password_hasher')->isPasswordValid($other, 'neues-passwort-1'));

        // Eigenes Konto: kein Löschen-Button, Passwort-Link führt auf "Passwort ändern"
        $crawler = $this->client->request('GET', '/users');
        self::assertCount(0, $crawler->filter('form[action="/users/'.$this->me->getId().'/delete"]'));
        $this->client->request('GET', '/users/'.$this->me->getId().'/edit');
        self::assertResponseRedirects('/account/password');

        // Löschen ohne gültigen Token schlägt fehl
        $this->client->request('POST', '/users/'.$id.'/delete', ['_token' => 'falsch']);
        $this->em->clear();
        self::assertNotNull($this->em->find(User::class, $id));

        // Selbst löschen geht nicht
        $this->client->request('POST', '/users/'.$this->me->getId().'/delete', ['_token' => 'egal']);
        $this->em->clear();
        self::assertNotNull($this->em->find(User::class, $this->me->getId()));

        $crawler = $this->client->request('GET', '/users');
        $this->client->submit($crawler->filter('form[action="/users/'.$id.'/delete"]')->form());
        self::assertResponseRedirects('/users');
        $this->em->clear();
        self::assertNull($this->em->find(User::class, $id));
    }
}
