<?php

namespace App\Tests\Controller;

use App\Entity\EdiConnection;
use App\Message\ProcessEdiConnection;
use App\Service\SecretEncryptor;
use App\Tests\DatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

class EdiConnectionControllerTest extends WebTestCase
{
    use DatabaseTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($this->em);
        $this->client->loginUser(self::createUser($this->em));
        (new Filesystem())->remove(static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test');
    }

    public function testLoginRequired(): void
    {
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testCreateConnection(): void
    {
        $crawler = $this->client->request('GET', '/connections/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Verbindung anlegen')->form();
        $form['edi_connection[name]'] = 'Partner Müller';
        $form['edi_connection[host]'] = 'sftp.example.org';
        $form['edi_connection[port]'] = '2222';
        $form['edi_connection[username]'] = 'mueller';
        $form['edi_connection[authType]'] = 'password';
        $form['edi_connection[plainPassword]'] = 'sehrgeheim';
        $form['edi_connection[rootDirectory]'] = 'mueller';
        $form['edi_connection[intervalMinutes]'] = '10';
        $form['edi_connection[timeoutSeconds]'] = '30';
        $this->client->submit($form);

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Partner Müller');

        /** @var EdiConnection $c */
        $c = $this->em->getRepository(EdiConnection::class)->findOneBy(['name' => 'Partner Müller']);
        self::assertNotNull($c);
        self::assertCount(2, $c->getDirectories());
        self::assertStringNotContainsString('sehrgeheim', (string) $c->getPasswordEncrypted());
        self::assertSame('sehrgeheim', static::getContainer()->get(SecretEncryptor::class)->decrypt($c->getPasswordEncrypted()));

        $root = static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test/mueller';
        self::assertDirectoryExists($root.'/in/save');
        self::assertDirectoryExists($root.'/out/save');

        // Bearbeiten ohne Passwort -> Passwort bleibt erhalten
        $crawler = $this->client->request('GET', '/connections/'.$c->getId().'/edit');
        $form = $crawler->selectButton('Änderungen speichern')->form();
        $form['edi_connection[intervalMinutes]'] = '15';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
        $c = $this->em->find(EdiConnection::class, $c->getId());
        self::assertSame(15, $c->getIntervalMinutes());
        self::assertSame('sehrgeheim', static::getContainer()->get(SecretEncryptor::class)->decrypt($c->getPasswordEncrypted()));
    }

    public function testValidationRejectsTraversalAndMissingPassword(): void
    {
        $crawler = $this->client->request('GET', '/connections/new');
        $form = $crawler->selectButton('Verbindung anlegen')->form();
        $form['edi_connection[name]'] = 'Böse';
        $form['edi_connection[host]'] = 'h';
        $form['edi_connection[username]'] = 'u';
        $form['edi_connection[authType]'] = 'password';
        $form['edi_connection[rootDirectory]'] = '../etc';
        $form['edi_connection[directories][0][localPath]'] = '../../x';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Bitte ein Passwort angeben.');
        self::assertSelectorTextContains('body', 'Nur Buchstaben, Ziffern');
        self::assertSame(0, $this->em->getRepository(EdiConnection::class)->count([]));
    }

    public function testRunNowDispatchesMessage(): void
    {
        $c = (new EdiConnection())->setName('x')->setHost('h')->setUsername('u')->setRootDirectory('x');
        $this->em->persist($c);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/connections/'.$c->getId());
        $this->client->submit($crawler->selectButton('Jetzt ausführen')->form());
        self::assertResponseRedirects();

        $transport = static::getContainer()->get('messenger.transport.async');
        $sent = $transport->getSent();
        self::assertCount(1, $sent);
        self::assertInstanceOf(ProcessEdiConnection::class, $sent[0]->getMessage());
        self::assertTrue($sent[0]->getMessage()->force);
    }

    public function testEditHostAndFingerprint(): void
    {
        $c = (new EdiConnection())->setName('Partner')->setHost('h')->setUsername('u')->setRootDirectory('partner')
            ->setHostKeyFingerprint('SHA256:old')->setPasswordEncrypted(static::getContainer()->get(SecretEncryptor::class)->encrypt('secret'));
        $this->em->persist($c);
        $this->em->flush();
        $id = $c->getId();

        $crawler = $this->client->request('GET', '/connections/'.$id.'/edit');
        $form = $crawler->selectButton('Änderungen speichern')->form();
        $form['edi_connection[host]'] = 'new-host';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
        $c = $this->em->find(EdiConnection::class, $id);
        self::assertSame('new-host', $c->getHost());
        self::assertNull($c->getHostKeyFingerprint());

        $c->setHostKeyFingerprint('SHA256:old');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/connections/'.$id.'/edit');
        $form = $crawler->selectButton('Änderungen speichern')->form();
        $form['edi_connection[port]'] = '2222';
        $form['edi_connection[hostKeyFingerprint]'] = 'SHA256:new';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
        $c = $this->em->find(EdiConnection::class, $id);
        self::assertSame(2222, $c->getPort());
        self::assertSame('SHA256:new', $c->getHostKeyFingerprint());
    }

    public function testRunSelectedFromOverview(): void
    {
        $ids = [];
        foreach (['A', 'B', 'C'] as $name) {
            $c = (new EdiConnection())->setName($name)->setHost('h')->setUsername('u')->setRootDirectory(strtolower($name));
            $this->em->persist($c);
            $this->em->flush();
            $ids[$name] = $c->getId();
        }
        $this->client->disableReboot();
        // Der In-Memory-Transport wird bei jedem Request zurückgesetzt -> jeweils direkt danach prüfen
        $transport = static::getContainer()->get('messenger.transport.async');
        $sentIds = fn () => array_map(fn ($e) => $e->getMessage()->connectionId, $transport->getSent());

        $crawler = $this->client->request('GET', '/');
        self::assertCount(3, $crawler->filter('input.run-select'));
        $token = $crawler->filter('#run-form input[name=_token]')->attr('value');

        // Ungültiges Token / nichts ausgewählt -> nichts passiert
        $this->client->request('POST', '/connections/run', ['_token' => 'falsch', 'ids' => [$ids['A']]]);
        $this->client->request('POST', '/connections/run', ['_token' => $token]);
        self::assertResponseRedirects('/');
        self::assertSame([], $sentIds());

        // Mehrfachauswahl
        $this->client->request('POST', '/connections/run', ['_token' => $token, 'ids' => [$ids['A'], $ids['C'], 999999]]);
        self::assertResponseRedirects('/');
        self::assertSame([$ids['A'], $ids['C']], $sentIds());
        foreach ($transport->getSent() as $envelope) {
            self::assertTrue($envelope->getMessage()->force);
        }
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-info', '2 Verbindungen');

        // Play-Button einer Zeile: nur diese, auch wenn andere angehakt sind
        $this->client->request('POST', '/connections/run', ['_token' => $token, 'only' => $ids['B'], 'ids' => [$ids['A']]]);
        self::assertSame([$ids['B']], $sentIds());
    }

    public function testCopyConnection(): void
    {
        $enc = static::getContainer()->get(SecretEncryptor::class);
        $c = (new EdiConnection())->setName('Partner')->setHost('h')->setPort(2222)->setUsername('u')->setRootDirectory('partner')
            ->setHostKeyFingerprint('SHA256:fp')->setDebugLog(true)->setIntervalMinutes(7)
            ->setPasswordEncrypted($enc->encrypt('secret'));
        $c->addDirectory((new \App\Entity\EdiDirectory())->setDirection(\App\Enum\Direction::Inbound)->setRemotePath('out')->setLocalPath('in')->setFilePattern('*.xml')->setPriority(3));
        $c->addDirectory((new \App\Entity\EdiDirectory())->setDirection(\App\Enum\Direction::Outbound)->setRemotePath('in')->setLocalPath('out'));
        $c->markRun('error', 'kaputt');
        $this->em->persist($c);
        $this->em->flush();
        $id = $c->getId();

        $crawler = $this->client->request('GET', '/');
        self::assertCount(1, $crawler->filter('a[href="/connections/'.$id.'/copy"]'));

        // Vorbelegt mit freiem Namen und Root-Verzeichnis, noch nichts gespeichert
        $crawler = $this->client->request('GET', '/connections/'.$id.'/copy');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Verbindung kopieren');
        $form = $crawler->selectButton('Verbindung anlegen')->form();
        self::assertSame('Partner (Kopie)', $form['edi_connection[name]']->getValue());
        self::assertSame('partner-kopie', $form['edi_connection[rootDirectory]']->getValue());
        self::assertFalse($form['edi_connection[active]']->hasValue());
        self::assertCount(1, $this->em->getRepository(EdiConnection::class)->findAll());

        $form['edi_connection[name]'] = 'Partner Zwei';
        $form['edi_connection[rootDirectory]'] = 'partner2';
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em->clear();
        /** @var EdiConnection $copy */
        $copy = $this->em->getRepository(EdiConnection::class)->findOneBy(['name' => 'Partner Zwei']);
        self::assertNotNull($copy);
        self::assertNotSame($id, $copy->getId());
        self::assertFalse($copy->isActive());
        self::assertTrue($copy->isDebugLog());
        self::assertSame(['h', 2222, 'u', 'SHA256:fp', 7], [$copy->getHost(), $copy->getPort(), $copy->getUsername(), $copy->getHostKeyFingerprint(), $copy->getIntervalMinutes()]);
        self::assertSame('secret', $enc->decrypt($copy->getPasswordEncrypted()));
        self::assertNull($copy->getLastStatus());
        self::assertCount(2, $copy->getDirectories());
        $first = $copy->getDirectories()->first();
        self::assertSame(['out', 'in', '*.xml', 3], [$first->getRemotePath(), $first->getLocalPath(), $first->getFilePattern(), $first->getPriority()]);
        self::assertDirectoryExists(static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test/partner2/in/save');

        // Vorlage unverändert, zweite Kopie bekommt die nächste freie Bezeichnung
        $original = $this->em->find(EdiConnection::class, $id);
        self::assertSame('partner', $original->getRootDirectory());
        self::assertCount(2, $original->getDirectories());
        $copy->setName('Partner (Kopie)')->setRootDirectory('partner-kopie');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/connections/'.$id.'/copy');
        $form = $crawler->selectButton('Verbindung anlegen')->form();
        self::assertSame('Partner (Kopie) 2', $form['edi_connection[name]']->getValue());
        self::assertSame('partner-kopie-2', $form['edi_connection[rootDirectory]']->getValue());
    }

    public function testDeleteConnectionFromEditForm(): void
    {
        $c = (new EdiConnection())->setName('Partner')->setHost('h')->setUsername('u')->setRootDirectory('partner');
        $this->em->persist($c);
        $this->em->flush();
        $id = $c->getId();
        $root = static::getContainer()->getParameter('kernel.project_dir').'/var/edi_test/partner';
        (new Filesystem())->mkdir($root);

        $this->client->request('GET', '/connections/new');
        self::assertSelectorNotExists('form[action$="/delete"]');
        $crawler = $this->client->request('GET', '/connections/'.$id.'/edit');
        // Löschen-Button öffnet einen Bestätigungsdialog mit eigenem POST-Formular
        self::assertCount(1, $crawler->filter('button[data-bs-target="#delete-connection-modal"]'));
        $form = $crawler->selectButton('Endgültig löschen')->form();

        $this->client->request('POST', '/connections/'.$id.'/delete', ['_token' => 'invalid']);
        $this->em->clear();
        self::assertNotNull($this->em->find(EdiConnection::class, $id));

        $this->client->submit($form);
        self::assertResponseRedirects('/');
        $this->em->clear();
        self::assertNull($this->em->find(EdiConnection::class, $id));
        self::assertDirectoryExists($root);
    }

    public function testToggleActiveFromOverview(): void
    {
        $c = (new EdiConnection())->setName('Partner')->setHost('h')->setUsername('u')->setRootDirectory('partner');
        $this->em->persist($c);
        $this->em->flush();
        $id = $c->getId();
        self::assertTrue($c->isActive());

        $crawler = $this->client->request('GET', '/');
        $form = $crawler->filter('form[action="/connections/'.$id.'/toggle"]')->form();
        $token = $form->get('_token')->getValue();

        // Ungültiges Token -> keine Änderung
        $this->client->request('POST', '/connections/'.$id.'/toggle', ['_token' => 'falsch', 'active' => '0'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertTrue($this->em->find(EdiConnection::class, $id)->isActive());

        // Ausschalten per fetch (JSON)
        $this->client->request('POST', '/connections/'.$id.'/toggle', ['_token' => $token, 'active' => '0'], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $body = json_decode($this->client->getResponse()->getContent(), true);
        self::assertFalse($body['active']);
        self::assertStringContainsString('Inaktiv', $body['status']);
        $this->em->clear();
        self::assertFalse($this->em->find(EdiConnection::class, $id)->isActive());

        // Einschalten ohne JavaScript (normales Formular)
        $this->client->request('POST', '/connections/'.$id.'/toggle', ['_token' => $token, 'active' => '1']);
        self::assertResponseRedirects('/');
        $this->em->clear();
        self::assertTrue($this->em->find(EdiConnection::class, $id)->isActive());
    }
}
