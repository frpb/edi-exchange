# EDI SFTP

[![Spenden mit PayPal](https://img.shields.io/badge/Spenden-PayPal-00457C?logo=paypal&logoColor=white)](https://paypal.me/DEINNAME)

Symfony-7.4-Anwendung zur Verwaltung von EDI-Partnern mit SFTP-Zugang.
Über eine Weboberfläche werden Verbindungen mit ein- und ausgehenden Verzeichnissen gepflegt;
Symfony Scheduler und Messenger holen die Daten regelmäßig ab bzw. liefern sie aus.

## Funktionsweise

```
EDI_DATA_DIR/                       (Docker: ./data/edi auf dem Host)
└── partner-mueller/                <- Root-Verzeichnis der Verbindung
    ├── in/                         <- eingehend: hier landen geladene Dateien zur Weiterverarbeitung
    │   └── save/                   <- Archivkopie jeder erfolgreich geladenen Datei
    └── out/                        <- ausgehend: hier abgelegte Dateien werden hochgeladen
        └── save/                   <- nach erfolgreichem Upload hierher verschoben
```

**Eingehend (Download)**
1. Dateien im Remote-Verzeichnis, die zum Dateimuster passen, werden als temporäre `.part`-Datei geladen und die Größe geprüft.
2. Eine Kopie wird in `<lokal>/save/` abgelegt, die Datei selbst im lokalen Verzeichnis bereitgestellt.
3. Erst danach wird die Datei auf dem Server gelöscht oder (einstellbar) in das Remote-Unterverzeichnis `save/` verschoben.

**Ausgehend (Upload)**
1. Alle regulären Dateien im lokalen Verzeichnis, die zum Muster passen und mindestens `EDI_MIN_FILE_AGE` Sekunden alt sind
   (Schutz vor halb geschriebenen Dateien), werden hochgeladen – optional als `.part` mit anschließendem Umbenennen.
2. Die Größe auf dem Server wird geprüft. Existiert die Datei auf dem Server bereits, wird nicht überschrieben (Fehler im Protokoll).
3. Nach Erfolg wird die lokale Datei nach `<lokal>/save/` verschoben.

Gleichnamige Dateien in `save/` bzw. im Eingangsverzeichnis werden nie überschrieben, sondern bekommen einen Zeitstempel angehängt.

**Zeitsteuerung**
- Der Scheduler (`messenger:consume scheduler_default`) prüft jede Minute, welche aktiven Verbindungen laut ihrem Intervall fällig sind,
  und stellt für jede eine `ProcessEdiConnection`-Nachricht in den Transport `async`.
- Der Worker (`messenger:consume async`) führt die Übertragung aus. Ein Lock pro Verbindung verhindert parallele Läufe derselben Verbindung,
  auch bei mehreren Workern.
- „Jetzt ausführen“ in der Oberfläche stellt einen Lauf sofort (unabhängig vom Intervall) in die Queue.

**Sicherheit**
- Passwörter, Private Keys und Passphrasen werden mit libsodium verschlüsselt in der Datenbank gespeichert (`EDI_ENCRYPTION_KEY`).
- Host-Key-Prüfung: Der SHA256-Fingerprint wird beim ersten Verbinden übernommen (oder vorab eingetragen) und danach bei jedem Verbindungsaufbau geprüft.
- Übersicht, Verbindungsdetails und Protokoll aktualisieren sich alle 10 Sekunden im Hintergrund
  (pausiert bei inaktivem Tab, abschaltbar über den Schalter „Live“ unten rechts).
- Die Oberfläche ist per Login geschützt (alle Seiten außer `/login` erfordern Anmeldung). Benutzer liegen in der Datenbank, jeder kann sein Passwort selbst ändern.
- Schutz gegen Passwort-Raten (max. 5 Fehlversuche/Minute), CSRF-Schutz für Login, Logout und alle Formulare.
- Session-Cookie `HttpOnly`, `SameSite=Lax`, bei HTTPS automatisch `Secure`; Session läuft nach 8 h Inaktivität ab.
- Apache sendet Sicherheits-Header (X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, HSTS bei HTTPS),
  versteckt seine Version und liefert keine versteckten Dateien (`.env`, `.git`, …) aus.
- **HTTPS:** Der Stack selbst spricht nur HTTP. Für den Zugriff von außen einen Reverse Proxy mit TLS davorschalten
  (z. B. Nginx Proxy Manager oder Traefik). Proxies im Docker-Netz werden automatisch erkannt (`TRUSTED_PROXIES`).

## Aufbau des Repos

```
Dockerfile, docker-compose.yml, docker-compose.test.yml   <- Docker / Portainer
docker/                                                    <- Apache-, PHP- und Entrypoint-Konfiguration
html/                                                      <- das Symfony-Projekt
```

## Start mit Docker / Portainer

Der Stack läuft **ohne jede Konfiguration**:

```bash
docker compose up -d --build
```

**Portainer:** *Stacks → Add stack → Repository*, Repository-URL eintragen (bei privatem Repo mit
Benutzer und Personal Access Token) und *Deploy the stack* klicken. Der Compose-Pfad `docker-compose.yml`
ist der Standard und muss nicht geändert werden.

| Service     | Aufgabe                                                              |
|-------------|----------------------------------------------------------------------|
| `init`      | erzeugt beim ersten Start alle Zugangsdaten und beendet sich         |
| `web`       | Website (Apache/PHP 8.4) auf Port 8470, führt die DB-Migrationen aus |
| `worker`    | Messenger-Worker für die SFTP-Übertragungen                          |
| `scheduler` | Symfony Scheduler, prüft jede Minute, welche Verbindungen fällig sind |
| `database`  | MySQL 8.4 (nicht von außen erreichbar)                               |

### Erster Login

Beim ersten Start erzeugt der Container `init` zufällige DB-Passwörter, Schlüssel und ein Admin-Passwort.
Sie liegen im Docker-Volume `secrets` und bleiben bei jedem Neustart oder Redeploy erhalten.
Das Admin-Passwort steht im Log von `init`:

- Portainer: *Containers → edi-init → Logs*
- Konsole: `docker compose logs init`

Benutzer ist `admin`. Das Passwort kannst du danach jederzeit in der Oberfläche ändern
(Schlüssel-Symbol unten links neben dem Benutzernamen, Seite *Passwort ändern*).

Die Benutzer liegen in der Datenbank (Tabelle `app_user`). Passwort vergessen oder weiteren Benutzer anlegen:

```bash
docker exec -it edi-web php bin/console app:user:password admin            # Passwort neu setzen
docker exec -it edi-web php bin/console app:user:password max --create     # neuen Benutzer anlegen
```

### EDI-Laufwerk

Die Root-Verzeichnisse aller EDI-Verbindungen liegen auf dem Host unter **`/mnt/edi`** und werden in den
Containern als `/data/edi` eingebunden. Am einfachsten hängst du dein Extra-Laufwerk dort ein
(z. B. über `/etc/fstab`). Ist es nicht eingehängt, legt Docker den Ordner `/mnt/edi` leer an.

### Optionale Einstellungen

Alles hat sinnvolle Standardwerte. Wer etwas ändern will, setzt in Portainer unter *Environment variables*:

| Variable          | Bedeutung                                                         | Standard   |
|-------------------|-------------------------------------------------------------------|------------|
| `EDI_DATA_PATH`   | Host-Pfad des EDI-Laufwerks                                       | `/mnt/edi` |
| `HTTP_PORT`       | Port der Weboberfläche                                            | `8470`     |
| `ADMIN_PASSWORD`  | Start-Passwort des ersten Admins (nur beim 1. Start)              | zufällig   |
| `EDI_KEY`         | bestehenden `EDI_ENCRYPTION_KEY` übernehmen (nur beim 1. Start)   | zufällig   |
| `EDI_DATA_MARKER` | Datei, die im Laufwerk liegen muss (z. B. `.edi-volume`), sonst starten die Container nicht | – |

### Test-SFTP-Server

```bash
docker compose -f docker-compose.yml -f docker-compose.test.yml up -d --build
```
Verbindung anlegen mit Host `sftp-test`, Port `22`, Benutzer `edi`, Passwort `edi`, Remote-Root `/`,
eingehend `upload/out` → `in`, ausgehend `out` → `upload/in`.

### Nützliche Befehle

```bash
docker compose ps                                       # Status
docker compose logs -f worker scheduler                 # Übertragungen live
docker compose exec web php bin/console app:edi:process # sofort alle Verbindungen ausführen
docker compose up -d --build                            # nach Code-Änderungen neu bauen
```

### Bestehende Daten übernehmen

Beim ersten Start `EDI_KEY` auf den bisherigen `EDI_ENCRYPTION_KEY` setzen, sonst sind gespeicherte
Passwörter nicht lesbar. Danach die Datenbank einspielen:

```bash
mysqldump -u web -p edi_server > dump.sql
docker compose exec -T database sh -c 'mysql -u root -p"$(cat /secrets/mysql_root_password)" edi_server' < dump.sql
```

Lokale EDI-Daten (`var/edi/*`) einfach nach `/mnt/edi` kopieren.

## Lokale Entwicklung ohne Docker

Alle Befehle im Ordner `html/` ausführen.

```bash
composer install
# .env.local: DATABASE_URL, EDI_ENCRYPTION_KEY setzen
php bin/console doctrine:migrations:migrate
symfony serve   # oder php -S 127.0.0.1:8000 -t public
php bin/console messenger:consume async scheduler_default -vv
```

Manuell (synchron, ohne Messenger) ausführen:

```bash
php bin/console app:edi:process        # alle aktiven Verbindungen
php bin/console app:edi:process 3      # nur Verbindung 3
```

## Tests

Im Ordner `html/`:

```bash
php bin/phpunit
# inkl. Ende-zu-Ende-Test gegen einen echten SFTP-Server:
docker run -d -p 2222:22 atmoz/sftp:alpine edi:edi:1001::upload/in,upload/out
EDI_TEST_SFTP=127.0.0.1:2222:edi:edi php bin/phpunit
```

## Konfiguration (Umgebungsvariablen)

| Variable                 | Bedeutung                                                          |
|--------------------------|--------------------------------------------------------------------|
| `EDI_DATA_DIR`           | Basisverzeichnis für alle Root-Verzeichnisse                       |
| `EDI_ENCRYPTION_KEY`     | Schlüssel für die Verschlüsselung der Zugangsdaten (nicht ändern, sobald Daten gespeichert sind) |
| `EDI_MIN_FILE_AGE`       | Mindestalter ausgehender Dateien in Sekunden (Standard 5)          |
| `EDI_LOG_RETENTION_DAYS` | Übertragungsprotokoll nach X Tagen löschen (Standard 90, 0 = nie)  |
| `ADMIN_USER`, `ADMIN_PASSWORD_HASH` | Name und Passwort-Hash des ersten Admins (nur solange noch kein Benutzer existiert) |
| `LOCK_DSN`               | Lock-Store; in Docker PostgreSQL-Advisory-Locks                    |

Zusätzlich schreibt der Monolog-Kanal `edi` ein rotierendes Protokoll nach `var/log/edi.log`.

## Unterstützen

Dir gefällt das Projekt und es spart dir Arbeit? Über eine kleine Spende freue ich mich sehr:

[![Spenden mit PayPal](https://img.shields.io/badge/Spenden-PayPal-00457C?logo=paypal&logoColor=white&style=for-the-badge)](https://paypal.me/DEINNAME)

Vielen Dank! ❤️
