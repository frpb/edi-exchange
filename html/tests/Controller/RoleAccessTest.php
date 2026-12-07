<?php

namespace App\Tests\Controller;

use App\Entity\EdiConnection;
use App\Entity\TransferLog;
use App\Enum\TransferStatus;
use App\Tests\DatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Rollen: Administrator (alles) und Benutzer (nur ansehen + Verbindungen ein-/ausschalten) */
class RoleAccessTest extends WebTestCase
{
    use DatabaseTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $connectionId;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ORIGIN' => 'http://localhost']);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($this->em);

        $c = (new EdiConnection())->setName('Partner')->setHost('h')->setUsername('u')->setRootDirectory('partner');
        $this->em->persist($c);
        $this->em->flush();
        $this->connectionId = $c->getId();
        foreach ([TransferStatus::Success, TransferStatus::Error, TransferStatus::Error] as $status) {
            $this->em->persist($this->log($c, $status));
        }
        $this->em->flush();
    }

    public function testUserCanOnlyViewAndToggle(): void
    {
        $user = self::createUser($this->em, 'leser', 'leser-passwort');
        $user->setAdmin(false);
        $this->em->flush();
        $this->client->loginUser($user);
        $id = $this->connectionId;

        // Ansehen erlaubt, Admin-Elemente ausgeblendet
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/connections/new"]'));
        self::assertCount(0, $crawler->filter('a[href="/connections/'.$id.'/edit"]'));
        self::assertCount(0, $crawler->filter('a[href="/connections/'.$id.'/copy"]'));
        self::assertCount(0, $crawler->filter('a[href="/users"]'));
        self::assertCount(1, $crawler->filter('.app-disks .app-disk-bar'));
        self::assertCount(1, $crawler->filter('form[action="/connections/'.$id.'/toggle"]'));
        $token = $crawler->filter('form[action="/connections/'.$id.'/toggle"] input[name=_token]')->attr('value');

        $crawler = $this->client->request('GET', '/connections/'.$id);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[action="/connections/'.$id.'/run"]'));
        self::assertCount(0, $crawler->filter('form[action="/connections/'.$id.'/test"]'));
        $crawler = $this->client->request('GET', '/logs');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action="/logs/delete"]'));
        $this->client->request('GET', '/account/password');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/account/mfa');
        self::assertResponseIsSuccessful();

        // Ein-/Ausschalten erlaubt
        $this->client->request('POST', '/connections/'.$id.'/toggle', ['_token' => $token, 'active' => '0'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->em->clear();
        self::assertFalse($this->em->find(EdiConnection::class, $id)->isActive());

        // Ausführen erlaubt (Detailseite und Auswahl in der Liste)
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('#run-form')->form(), ['ids' => [(string) $id]]);
        self::assertResponseRedirects('/');
        self::assertCount(1, static::getContainer()->get('messenger.transport.async')->getSent());

        // Alles andere verboten
        foreach ([
            ['GET', '/connections/new'],
            ['GET', '/connections/'.$id.'/edit'],
            ['GET', '/connections/'.$id.'/copy'],
            ['POST', '/connections/'.$id.'/delete'],
            ['POST', '/connections/'.$id.'/test'],
            ['POST', '/connections/'.$id.'/reset-hostkey'],
            ['POST', '/logs/delete'],
            ['GET', '/users'],
            ['GET', '/users/new'],
        ] as [$method, $url]) {
            $this->client->request($method, $url);
            self::assertResponseStatusCodeSame(403, $method.' '.$url);
        }
        $this->em->clear();
        self::assertNotNull($this->em->find(EdiConnection::class, $id));
        self::assertSame(3, $this->em->getRepository(TransferLog::class)->count([]));
    }

    public function testAdminCanDeleteLogs(): void
    {
        $this->client->loginUser(self::createUser($this->em));

        // Nur gefilterte Einträge (Status Fehler) löschen
        $crawler = $this->client->request('GET', '/logs?status=error');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action="/logs/delete"]')->form());
        self::assertResponseRedirects('/logs?status=error');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '2 Protokolleinträge gelöscht.');
        self::assertSame(1, $this->em->getRepository(TransferLog::class)->count([]));

        // Ohne gültiges Token passiert nichts
        $this->client->request('POST', '/logs/delete', ['_token' => 'falsch']);
        self::assertSame(1, $this->em->getRepository(TransferLog::class)->count([]));

        // Alles löschen
        $crawler = $this->client->request('GET', '/logs');
        $this->client->submit($crawler->filter('form[action="/logs/delete"]')->form());
        self::assertResponseRedirects('/logs');
        self::assertSame(0, $this->em->getRepository(TransferLog::class)->count([]));
    }

    public function testLogDateRangeFilterAndDelete(): void
    {
        $this->client->loginUser(self::createUser($this->em));
        $conn = $this->em->getConnection();
        // Einträge auf feste Tage legen: 01.12., 03.12., 05.12.
        $ids = $conn->fetchFirstColumn('SELECT id FROM transfer_log ORDER BY id');
        foreach (['2026-12-01 10:00:00', '2026-12-03 23:59:00', '2026-12-05 08:00:00'] as $i => $ts) {
            $conn->executeStatement('UPDATE transfer_log SET created_at = ? WHERE id = ?', [$ts, $ids[$i]]);
        }

        // "bis" zählt einschließlich des ganzen Tages
        $crawler = $this->client->request('GET', '/logs?from=2026-12-02&to=2026-12-03');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-live="log-count"]', '1 Einträge');
        self::assertSame('2026-12-02', $crawler->filter('input[name=from]')->first()->attr('value'));

        // Vertauscht eingegeben -> wird getauscht
        $this->client->request('GET', '/logs?from=2026-12-05&to=2026-12-01');
        self::assertSelectorTextContains('[data-live="log-count"]', '3 Einträge');

        // Nur "von", ungültiges Datum wird ignoriert
        $this->client->request('GET', '/logs?from=2026-12-04&to=quatsch');
        self::assertSelectorTextContains('[data-live="log-count"]', '1 Einträge');

        // Löschen berücksichtigt den Zeitraum
        $crawler = $this->client->request('GET', '/logs?to=2026-12-03');
        $this->client->submit($crawler->filter('form[action="/logs/delete"]')->form());
        self::assertResponseRedirects('/logs?to=2026-12-03');
        self::assertSame(1, $this->em->getRepository(TransferLog::class)->count([]));
    }

    private function log(EdiConnection $c, TransferStatus $status): TransferLog
    {
        return new TransferLog($c, $status, message: 'Test '.$status->value);
    }
}
