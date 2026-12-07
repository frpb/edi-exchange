<?php

namespace App\Controller;

use App\Entity\EdiConnection;
use App\Entity\EdiDirectory;
use App\Enum\AuthType;
use App\Enum\Direction;
use App\Enum\TransferStatus;
use App\Form\EdiConnectionType;
use App\Message\ProcessEdiConnection;
use App\Repository\EdiConnectionRepository;
use App\Repository\TransferLogRepository;
use App\Service\EdiTransferService;
use App\Service\LocalStorage;
use App\Service\SecretEncryptor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class EdiConnectionController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecretEncryptor $encryptor,
        private readonly LocalStorage $storage,
    ) {
    }

    #[Route('/', name: 'connection_index', methods: ['GET'])]
    public function index(EdiConnectionRepository $repo, TransferLogRepository $logs): Response
    {
        $connections = $repo->findBy([], ['name' => 'ASC']);

        return $this->render('connection/index.html.twig', [
            'connections' => $connections,
            'logs' => $logs->findLatest(null, 15),
            'stats' => $logs->statsSince(new \DateTimeImmutable('-24 hours')),
            'activeCount' => \count(array_filter($connections, fn (EdiConnection $c) => $c->isActive())),
            'failingCount' => \count(array_filter($connections, fn (EdiConnection $c) => $c->isActive() && 'error' === $c->getLastStatus())),
        ]);
    }

    #[Route('/connections/new', name: 'connection_new', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function new(Request $request): Response
    {
        $connection = new EdiConnection();
        $connection->addDirectory((new EdiDirectory())->setDirection(Direction::Inbound)->setRemotePath('out')->setLocalPath('in'));
        $connection->addDirectory((new EdiDirectory())->setDirection(Direction::Outbound)->setRemotePath('in')->setLocalPath('out'));

        $form = $this->createForm(EdiConnectionType::class, $connection);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $this->applySecrets($form, $connection) && $form->isValid()) {
            $this->em->persist($connection);
            $this->em->flush();
            $this->storage->ensureStructure($connection);
            $this->addFlash('success', sprintf('Verbindung "%s" wurde angelegt.', $connection->getName()));

            return $this->redirectToRoute('connection_show', ['id' => $connection->getId()]);
        }

        return $this->render('connection/form.html.twig', ['form' => $form, 'connection' => $connection]);
    }

    #[Route('/connections/{id}', name: 'connection_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(EdiConnection $connection, TransferLogRepository $logs): Response
    {
        $paths = [];
        foreach ($connection->getDirectories() as $directory) {
            $paths[$directory->getId()] = $this->storage->getDirectoryPath($directory);
        }

        return $this->render('connection/show.html.twig', [
            'connection' => $connection,
            'root' => $this->storage->getConnectionRoot($connection),
            'paths' => $paths,
            'logs' => $logs->findLatest($connection, 200),
        ]);
    }

    #[Route('/connections/{id}/edit', name: 'connection_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_ADMIN')]
    public function edit(Request $request, EdiConnection $connection): Response
    {
        $oldHost = $connection->getHost().':'.$connection->getPort();
        $oldFingerprint = $connection->getHostKeyFingerprint();
        $form = $this->createForm(EdiConnectionType::class, $connection, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $this->applySecrets($form, $connection) && $form->isValid()) {
            // Neuer Server -> alten Host-Key nicht weiterverwenden, sofern nicht explizit eingetragen
            if ($oldHost !== $connection->getHost().':'.$connection->getPort() && $oldFingerprint === $connection->getHostKeyFingerprint()) {
                $connection->setHostKeyFingerprint(null);
            }
            $this->em->flush();
            $this->storage->ensureStructure($connection);
            $this->addFlash('success', 'Änderungen gespeichert.');

            return $this->redirectToRoute('connection_show', ['id' => $connection->getId()]);
        }

        return $this->render('connection/form.html.twig', ['form' => $form, 'connection' => $connection]);
    }

    /** Verbindung kopieren: Formular mit allen Einstellungen der Vorlage, gespeichert wird erst beim Absenden. */
    #[Route('/connections/{id}/copy', name: 'connection_copy', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_ADMIN')]
    public function copy(Request $request, EdiConnection $source, EdiConnectionRepository $repo): Response
    {
        $connection = $source->createCopy(
            $this->freeValue($source->getName().' (Kopie)', ' ', 100, fn (string $v) => null !== $repo->findOneBy(['name' => $v])),
            $this->freeValue($source->getRootDirectory().'-kopie', '-', 100, fn (string $v) => null !== $repo->findOneBy(['rootDirectory' => $v])),
        );

        $form = $this->createForm(EdiConnectionType::class, $connection, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $this->applySecrets($form, $connection) && $form->isValid()) {
            $this->em->persist($connection);
            $this->em->flush();
            $this->storage->ensureStructure($connection);
            $this->addFlash('success', sprintf('Verbindung "%s" wurde als Kopie von "%s" angelegt.', $connection->getName(), $source->getName()));

            return $this->redirectToRoute('connection_show', ['id' => $connection->getId()]);
        }

        return $this->render('connection/form.html.twig', ['form' => $form, 'connection' => $connection, 'copyOf' => $source]);
    }

    /** Erster freier Wert: "x", "x 2", "x 3" … (auf die Feldlänge gekürzt) */
    private function freeValue(string $base, string $separator, int $maxLength, callable $taken): string
    {
        for ($i = 1; ; ++$i) {
            $suffix = 1 === $i ? '' : $separator.$i;
            $value = mb_substr($base, 0, $maxLength - mb_strlen($suffix)).$suffix;
            if (!$taken($value)) {
                return $value;
            }
        }
    }

    #[Route('/connections/{id}/delete', name: 'connection_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(Request $request, EdiConnection $connection): Response
    {
        if (!$this->isCsrfTokenValid('delete'.$connection->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('danger', 'Löschen fehlgeschlagen: Das Formular ist abgelaufen. Bitte die Seite neu laden und erneut versuchen.');

            return $this->redirectToRoute('connection_show', ['id' => $connection->getId()], Response::HTTP_SEE_OTHER);
        }

        $name = $connection->getName();
        $this->em->remove($connection);
        $this->em->flush();
        $this->addFlash('success', sprintf('Verbindung "%s" gelöscht. Die lokalen Dateien bleiben erhalten.', $name));

        return $this->redirectToRoute('connection_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * Verbindung ein-/ausschalten (Schieberegler in der Übersicht).
     * Antwortet bei fetch()-Aufrufen mit JSON, sonst mit Weiterleitung auf die Übersicht.
     */
    #[Route('/connections/{id}/toggle', name: 'connection_toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggle(Request $request, EdiConnection $connection): Response
    {
        $json = \in_array('application/json', $request->getAcceptableContentTypes(), true) || $request->isXmlHttpRequest();

        if (!$this->isCsrfTokenValid('toggle-connection', $request->getPayload()->getString('_token'))) {
            $message = 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden.';
            if ($json) {
                return $this->json(['error' => $message], Response::HTTP_FORBIDDEN);
            }
            $this->addFlash('danger', $message);

            return $this->redirectToRoute('connection_index', [], Response::HTTP_SEE_OTHER);
        }

        $connection->setActive($request->getPayload()->getBoolean('active'));
        $this->em->flush();

        if ($json) {
            return $this->json([
                'active' => $connection->isActive(),
                'status' => $this->renderView('connection/_status.html.twig', ['connection' => $connection]),
            ]);
        }
        $this->addFlash('success', sprintf('Verbindung "%s" %s.', $connection->getName(), $connection->isActive() ? 'eingeschaltet' : 'ausgeschaltet'));

        return $this->redirectToRoute('connection_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * Ausgewählte Verbindungen aus der Übersicht sofort ausführen (Administratoren und Benutzer).
     * "only" = Play-Button einer einzelnen Zeile, sonst alle angehakten "ids[]".
     */
    #[Route('/connections/run', name: 'connection_run_selected', methods: ['POST'])]
    public function runSelected(Request $request, EdiConnectionRepository $repo, MessageBusInterface $bus): Response
    {
        if (!$this->isCsrfTokenValid('run-connections', $request->getPayload()->getString('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden und erneut versuchen.');

            return $this->redirectToRoute('connection_index', [], Response::HTTP_SEE_OTHER);
        }

        $only = $request->getPayload()->getInt('only');
        $ids = $only > 0 ? [$only] : array_map('intval', $request->getPayload()->all('ids'));
        $connections = [] === $ids ? [] : $repo->findBy(['id' => array_values(array_unique($ids))], ['name' => 'ASC']);

        if ([] === $connections) {
            $this->addFlash('warning', 'Bitte mindestens eine Verbindung auswählen.');

            return $this->redirectToRoute('connection_index', [], Response::HTTP_SEE_OTHER);
        }

        foreach ($connections as $connection) {
            $bus->dispatch(new ProcessEdiConnection($connection->getId(), force: true));
        }
        $names = array_map(fn (EdiConnection $c) => $c->getName(), $connections);
        $this->addFlash('info', 1 === \count($names)
            ? sprintf('"%s" wurde in die Warteschlange gestellt. Das Ergebnis erscheint gleich im Protokoll.', $names[0])
            : sprintf("%d Verbindungen wurden in die Warteschlange gestellt. Die Ergebnisse erscheinen gleich im Protokoll.\n%s", \count($names), implode(', ', $names)));

        return $this->redirectToRoute('connection_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/connections/{id}/run', name: 'connection_run', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function run(Request $request, EdiConnection $connection, MessageBusInterface $bus): Response
    {
        if ($this->isCsrfTokenValid('run'.$connection->getId(), (string) $request->request->get('_token'))) {
            $bus->dispatch(new ProcessEdiConnection($connection->getId(), force: true));
            $this->addFlash('info', 'Abruf wurde in die Warteschlange gestellt. Das Ergebnis erscheint gleich im Protokoll.');
        }

        return $this->redirectToRoute('connection_show', ['id' => $connection->getId()]);
    }

    #[Route('/connections/{id}/test', name: 'connection_test', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_ADMIN')]
    public function test(Request $request, EdiConnection $connection, EdiTransferService $transfer): Response
    {
        if ($this->isCsrfTokenValid('test'.$connection->getId(), (string) $request->request->get('_token'))) {
            try {
                $this->addFlash('success', $transfer->test($connection));
            } catch (\Throwable $e) {
                $this->addFlash('danger', 'Verbindungstest fehlgeschlagen: '.$e->getMessage());
            }
        }

        return $this->redirectToRoute('connection_show', ['id' => $connection->getId()]);
    }

    #[Route('/connections/{id}/reset-hostkey', name: 'connection_reset_hostkey', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_ADMIN')]
    public function resetHostKey(Request $request, EdiConnection $connection): Response
    {
        if ($this->isCsrfTokenValid('hostkey'.$connection->getId(), (string) $request->request->get('_token'))) {
            $connection->setHostKeyFingerprint(null);
            $this->em->flush();
            $this->addFlash('warning', 'Host-Key zurückgesetzt. Er wird beim nächsten Verbindungsaufbau neu übernommen.');
        }

        return $this->redirectToRoute('connection_show', ['id' => $connection->getId()]);
    }

    #[Route('/logs', name: 'log_index', methods: ['GET'])]
    public function logs(Request $request, TransferLogRepository $logs, EdiConnectionRepository $connections): Response
    {
        $filter = $this->logFilter($request->query);
        $connection = $filter['connection'] ? $connections->find($filter['connection']) : null;

        return $this->render('connection/logs.html.twig', [
            'logs' => $logs->findLatest($connection, 500, $filter['status'], $filter['direction'], $filter['q'], $filter['fromDate'], $filter['untilDate']),
            'total' => $logs->countMatching($connection, $filter['status'], $filter['direction'], $filter['q'], $filter['fromDate'], $filter['untilDate']),
            'connections' => $connections->findBy([], ['name' => 'ASC']),
            'filter' => $filter,
        ]);
    }

    /** Protokoll löschen – alle Einträge, die zum aktuellen Filter passen (ohne Filter: alles). Nur für Admins. */
    #[Route('/logs/delete', name: 'log_delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function deleteLogs(Request $request, TransferLogRepository $logs, EdiConnectionRepository $connections): Response
    {
        $filter = $this->logFilter($request->request);
        $back = array_filter([
            'connection' => $filter['connection'],
            'status' => $filter['status']?->value,
            'direction' => $filter['direction']?->value,
            'q' => $filter['q'],
            'from' => $filter['from'],
            'to' => $filter['to'],
        ], static fn ($v) => null !== $v && '' !== $v);

        if (!$this->isCsrfTokenValid('delete-logs', $request->getPayload()->getString('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden und erneut versuchen.');

            return $this->redirectToRoute('log_index', $back, Response::HTTP_SEE_OTHER);
        }

        $connection = $filter['connection'] ? $connections->find($filter['connection']) : null;
        $count = $logs->deleteMatching($connection, $filter['status'], $filter['direction'], $filter['q'], $filter['fromDate'], $filter['untilDate']);
        $this->addFlash('success', sprintf('%d Protokolleintr%s gelöscht.', $count, 1 === $count ? 'ag' : 'äge'));

        return $this->redirectToRoute('log_index', $back, Response::HTTP_SEE_OTHER);
    }

    /**
     * Filter des Protokolls aus GET-Parametern (Anzeige) bzw. POST-Feldern (Löschen).
     * Zeitraum: "from"/"to" als Datum (JJJJ-MM-TT), "bis" zählt einschließlich des ganzen Tages.
     *
     * @return array{connection: ?int, status: ?TransferStatus, direction: ?Direction, q: string, from: ?string, to: ?string, fromDate: ?\DateTimeImmutable, untilDate: ?\DateTimeImmutable}
     */
    private function logFilter(InputBag $params): array
    {
        // getInt() wirft bei leerem/ungültigem Wert ("Alle Verbindungen" sendet connection=) eine Exception
        $connectionId = $params->getString('connection');

        $from = self::parseDate($params->getString('from'));
        $to = self::parseDate($params->getString('to'));
        if (null !== $from && null !== $to && $from > $to) {
            [$from, $to] = [$to, $from];   // vertauscht eingegeben
        }

        return [
            'connection' => ctype_digit($connectionId) && (int) $connectionId > 0 ? (int) $connectionId : null,
            'status' => TransferStatus::tryFrom($params->getString('status')),
            'direction' => Direction::tryFrom($params->getString('direction')),
            'q' => trim($params->getString('q')),
            'from' => $from?->format('Y-m-d'),
            'to' => $to?->format('Y-m-d'),
            'fromDate' => $from,
            'untilDate' => $to?->modify('+1 day'),
        ];
    }

    private static function parseDate(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));

        return false !== $date && $date->format('Y-m-d') === trim($value) ? $date : null;
    }

    /**
     * Übernimmt Passwort/Key aus den ungemappten Feldern verschlüsselt in die Entity.
     * Leere Felder behalten beim Bearbeiten den gespeicherten Wert.
     */
    private function applySecrets(FormInterface $form, EdiConnection $connection): bool
    {
        $password = (string) $form->get('plainPassword')->getData();
        $key = trim((string) $form->get('privateKey')->getData());
        $passphrase = (string) $form->get('privateKeyPassphrase')->getData();

        if ('' !== $password) {
            $connection->setPasswordEncrypted($this->encryptor->encrypt($password));
        }
        if ('' !== $key) {
            $connection->setPrivateKeyEncrypted($this->encryptor->encrypt($key."\n"));
        }
        if ('' !== $passphrase) {
            $connection->setPrivateKeyPassphraseEncrypted($this->encryptor->encrypt($passphrase));
        }

        if (AuthType::Password === $connection->getAuthType()) {
            if (null === $connection->getPasswordEncrypted()) {
                $form->get('plainPassword')->addError(new FormError('Bitte ein Passwort angeben.'));
            }
            $connection->setPrivateKeyEncrypted(null)->setPrivateKeyPassphraseEncrypted(null);
        } else {
            if (null === $connection->getPrivateKeyEncrypted()) {
                $form->get('privateKey')->addError(new FormError('Bitte einen Private Key angeben.'));
            } elseif ('' !== $key) {
                try {
                    $loaded = \phpseclib3\Crypt\PublicKeyLoader::load($key, '' !== $passphrase ? $passphrase : false);
                    if (!$loaded instanceof \phpseclib3\Crypt\Common\PrivateKey) {
                        $form->get('privateKey')->addError(new FormError('Das ist kein Private Key.'));
                    }
                } catch (\Throwable) {
                    $form->get('privateKey')->addError(new FormError('Der Key konnte nicht gelesen werden (Format oder Passphrase falsch).'));
                }
            }
            $connection->setPasswordEncrypted(null);
        }

        // Mehrere Einträge mit demselben lokalen Verzeichnis sind erlaubt, aber nicht gemischt
        // eingehend + ausgehend: heruntergeladene Dateien würden sonst sofort wieder hochgeladen.
        $directions = [];
        foreach ($connection->getDirectories() as $directory) {
            $directions[$directory->getLocalPath()][$directory->getDirection()->value] = true;
        }
        foreach ($directions as $path => $used) {
            if (\count($used) > 1) {
                $form->addError(new FormError(sprintf('Das lokale Verzeichnis "%s" kann nicht gleichzeitig für eingehende und ausgehende Übertragungen verwendet werden.', $path)));
            }
        }

        return true;
    }
}
