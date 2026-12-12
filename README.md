# EDI SFTP "Aktiver SFTP Client für aktiven Datenaustausch"

[![Spenden mit PayPal](https://img.shields.io/badge/Spenden-PayPal-00457C?logo=paypal&logoColor=white)](https://paypal.me/frpi)

Symfony-7.4-Anwendung zur Verwaltung von EDI-Partnern mit SFTP-Zugang.
Über eine Weboberfläche werden Verbindungen mit ein- und ausgehenden Verzeichnissen gepflegt;
Symfony Scheduler und Messenger holen die Daten regelmäßig ab bzw. liefern sie aus.

Ideal für den Austausch von Fortras100 Dateien im Logistik Bereich.


## Funktionsweise

```
EDI-Laufwerk (Host: /mnt/edi, im Container /data/edi)
├── prod/                           <- EDI_DATA_DIR: Produktivdaten
│   └── partner-mueller/            <- Root-Verzeichnis der Verbindung
│       ├── in/                     <- eingehend: hier landen geladene Dateien zur Weiterverarbeitung
│       │   └── save/               <- Kopie jeder erfolgreich geladenen Datei
│       └── out/                    <- ausgehend: hier abgelegte Dateien werden hochgeladen
│           └── save/               <- nach erfolgreichem Upload hierher verschoben
└── archiv/                         <- EDI_ARCHIVE_DIR: monatliche Archive der save-Ordner
    └── edi-save_2026-10-01_bis_2026-10-31.tar.gz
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
- Im Protokoll stehen übertragene Dateien einzeln und Verbindungsfehler als „Fehler“. Zur Fehlersuche lässt sich pro
  Verbindung das **Debug-Protokoll** einschalten (Verbindung bearbeiten): Dann wird auch jeder Lauf ohne Dateien als
  „Verbunden“ eingetragen (Filter „Verbunden (ohne Datei)“). Standard: aus, weil das viele Einträge erzeugt.

**Sicherheit**
- Passwörter, Private Keys und Passphrasen werden mit libsodium verschlüsselt in der Datenbank gespeichert (`EDI_ENCRYPTION_KEY`).
- Host-Key-Prüfung: Der SHA256-Fingerprint wird beim ersten Verbinden übernommen (oder vorab eingetragen) und danach bei jedem Verbindungsaufbau geprüft.
- Übersicht, Verbindungsdetails und Protokoll aktualisieren sich alle 10 Sekunden im Hintergrund
  (pausiert bei inaktivem Tab, abschaltbar über den Schalter „Live“ unten rechts).
- Die Oberfläche ist per Login geschützt (alle Seiten außer `/login` erfordern Anmeldung). Benutzer liegen in der Datenbank, jeder kann sein Passwort selbst ändern. Benutzerverwaltung unter *Benutzer*, Rollen Administrator und Benutzer (nur ansehen + ein-/ausschalten).
- Schutz gegen Passwort-Raten (max. 5 Fehlversuche/Minute), CSRF-Schutz für Login, Logout und alle Formulare.
- Optionale Zwei-Faktor-Anmeldung (MFA) pro Benutzer mit Authenticator-App (TOTP) und Backup-Codes, siehe unten.
  Das TOTP-Geheimnis liegt verschlüsselt (`EDI_ENCRYPTION_KEY`), Backup-Codes nur als Hash in der Datenbank.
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
| `init-db`   | führt nach dem Start der Datenbank die Migrationen aus, legt den ersten Admin an und beendet sich |
| `web`       | Website (Apache/PHP 8.4) auf Port 8470                               |
| `worker`    | Messenger-Worker für die SFTP-Übertragungen                          |
| `scheduler` | Symfony Scheduler, prüft jede Minute, welche Verbindungen fällig sind |
| `database`  | MySQL 8.4 (nicht von außen erreichbar)                               |

Startreihenfolge: `init` → `database` (healthy) → `init-db` → `web`, `worker`, `scheduler`.
`init-db` läuft bei jedem `docker compose up` bzw. Redeploy in Portainer erneut und spielt neue Migrationen ein.
Schlägt eine Migration fehl, starten `web`, `worker` und `scheduler` nicht. Die Ursache steht im Log von `init-db`
(Portainer: *Containers → edi-init-db → Logs*, Konsole: `docker compose logs init-db`).

### Erster Login

Beim ersten Start erzeugt der Container `init` zufällige DB-Passwörter, Schlüssel und ein Admin-Passwort.
Sie liegen im Docker-Volume `secrets` und bleiben bei jedem Neustart oder Redeploy erhalten.
Das Admin-Passwort steht im Log von `init`:

- Portainer: *Containers → edi-init → Logs*
- Konsole: `docker compose logs init`

Benutzer ist `admin`. Das Passwort kannst du danach jederzeit in der Oberfläche ändern
(Schlüssel-Symbol unten links neben dem Benutzernamen, Seite *Passwort ändern*).

Weitere Benutzer legst du als Administrator in der Oberfläche unter **Benutzer** (Navigation links) an. Dort kannst du
auch die Berechtigung und das Passwort eines anderen Benutzers ändern, seine Zwei-Faktor-Anmeldung zurücksetzen oder
ihn löschen. Das eigene Konto lässt sich dort weder löschen noch herabstufen.

| Berechtigung      | Darf                                                                                              |
|-------------------|---------------------------------------------------------------------------------------------------|
| **Administrator** | alles: Verbindungen anlegen/kopieren/bearbeiten/löschen, testen, ausführen, Protokoll löschen, Benutzerverwaltung |
| **Benutzer**      | Verbindungen, Details und Protokoll ansehen, Verbindungen in der Liste per Schalter ein-/ausschalten, Verbindungen sofort ausführen (einzeln oder mehrere per Auswahl), eigenes Passwort und MFA |

Sofort ausführen: in der Liste über den Play-Button einer Zeile oder mehrere Verbindungen anhaken und
„Ausgewählte ausführen“. Das läuft unabhängig vom Intervall, auch bei ausgeschalteten Verbindungen.

Protokoll löschen: Seite *Protokoll* → „Protokoll löschen“. Ist ein Filter gesetzt (Verbindung, Status, Richtung,
Suche), werden nur die passenden Einträge gelöscht. Unabhängig davon löscht der Scheduler alte Einträge
automatisch nach `EDI_LOG_RETENTION_DAYS` Tagen.

Die Benutzer liegen in der Datenbank (Tabelle `app_user`). Ohne Oberfläche (z. B. wenn niemand mehr hineinkommt):

```bash
docker exec -it edi-web php bin/console app:user:password admin            # Passwort neu setzen
docker exec -it edi-web php bin/console app:user:password max --create     # neuen Administrator anlegen
```

### Zwei-Faktor-Anmeldung (MFA)

Jeder Benutzer kann für sein Konto selbst eine Zwei-Faktor-Anmeldung einrichten:
Schild-Symbol unten links neben dem Benutzernamen → Seite *Zwei-Faktor-Anmeldung*.

1. QR-Code mit einer Authenticator-App scannen (Microsoft/Google Authenticator, Aegis, 2FAS, Passwort-Manager mit TOTP …).
2. Den 6-stelligen Code aus der App eingeben → MFA ist aktiv.
3. Es werden 10 **Backup-Codes** angezeigt (nur einmal!). Jeder ersetzt einmalig den App-Code, z. B. wenn das Handy weg ist.

Danach wird bei jeder Anmeldung nach dem Passwort der Code aus der App abgefragt. Auf derselben Seite lassen sich
neue Backup-Codes erzeugen oder MFA wieder ausschalten (jeweils mit Passwort-Bestätigung). Neues Handy:
MFA ausschalten und direkt neu einrichten.

- Fehlversuche bei der Code-Eingabe zählen in dieselbe Sperre wie falsche Passwörter (5/Minute).
- Ein Code kann nicht zweimal benutzt werden.
- Die Uhrzeit von Server und Handy muss stimmen (Toleranz ±15 Sekunden zusätzlich zum 30-Sekunden-Fenster).
- Wird `EDI_ENCRYPTION_KEY` geändert, lassen sich die MFA-Geheimnisse nicht mehr lesen und die Anmeldung
  schlägt für diese Benutzer fehl → MFA zurücksetzen (siehe unten) und neu einrichten.

Handy verloren und keine Backup-Codes mehr? MFA eines Benutzers auf dem Server zurücksetzen:

```bash
docker exec -it edi-web php bin/console app:user:mfa-reset --list     # wer hat MFA eingerichtet?
docker exec -it edi-web php bin/console app:user:mfa-reset admin      # MFA für "admin" ausschalten
```

### EDI-Laufwerk

Das EDI-Laufwerk liegt auf dem Host unter **`/mnt/edi`** und wird in den Containern als `/data/edi`
eingebunden. Am einfachsten hängst du dein Extra-Laufwerk dort ein (z. B. über `/etc/fstab`).
Ist es nicht eingehängt, legt Docker den Ordner `/mnt/edi` leer an.

Darin gibt es zwei Bereiche, die `init-db` beim Start anlegt:

- **`prod/`** – Produktivdaten: die Root-Verzeichnisse aller Verbindungen (z. B. `/mnt/edi/prod/partner-mueller/in`)
- **`archiv/`** – monatliche tar.gz-Archive der `save`-Ordner (siehe *Archivierung*)

Die Ordnernamen lassen sich mit `EDI_PROD_FOLDER` und `EDI_ARCHIVE_FOLDER` übersteuern (z. B. `daten` und
`sicherung`). Erlaubt sind einfache Ordnernamen ohne `/`, beide müssen verschieden sein. Werden die Namen bei
bestehenden Daten geändert, die Ordner vorher auf dem Host umbenennen und Pfade in anderen Systemen anpassen,
sonst bricht `init-db` mit einer Anleitung ab.

**Umstieg von der alten Struktur** (Verbindungsordner direkt in `/mnt/edi`): `init-db` erkennt das und bricht mit
einer Anleitung ab, statt Daten selbst zu verschieben, denn andere Systeme (z. B. das ERP) greifen evtl. auf diese
Pfade zu. Einmalig auf dem Host verschieben, Pfade in anderen Systemen anpassen und den Stack neu starten:

```bash
cd /mnt/edi && mkdir -p prod && mv partner-mueller partner-meier prod/
```

Links im Menü zeigt ein Balken die Belegung des EDI-Laufwerks mit dem freien Speicher (grün, ab 80 % gelb,
ab 90 % rot). Liegen `prod/` und `archiv/` auf verschiedenen Laufwerken, gibt es je einen Balken.

### Archivierung der save-Ordner

Einmal im Monat (beim ersten Scheduler-Lauf des Monats, 02:30 Uhr) werden alle Dateien aus den lokalen
`save`-Ordnern, die älter als 30 Tage sind, in **ein** Archiv gepackt:

- Ablage: `archiv/edi-save_<ältestes Datum>_bis_<neuestes Datum>.tar.gz`
- Inhalt: alle Verbindungen mit der originalen Ordnerstruktur (`partner-mueller/in/save/…`), auch Ordner von
  inzwischen gelöschten Verbindungen
- Zusätzlich `protokoll/<root>.csv` je Verbindung: das Übertragungsprotokoll seit dem letzten Archiv
  (Semikolon-getrennt, lässt sich direkt in Excel öffnen). Jeder Eintrag landet genau einmal in einem Archiv,
  auch aus Zeiten ohne Dateien.
- Das Protokoll in der Datenbank wird nach 90 Tagen gelöscht (`EDI_LOG_RETENTION_DAYS`), aber **nur, wenn es schon
  in einem Archiv steckt**. Die Archive selbst werden nie automatisch gelöscht.
- Die Originale werden erst gelöscht, nachdem das Archiv vollständig geschrieben und geprüft wurde.
- Ausgelegt für sehr viele Dateien: Dateilisten werden gestreamt (getestet mit 300.000 Dateien bei 64 MB
  Speicherlimit, ca. 1,5 Minuten). Vor dem Packen wird geprüft, ob genug Platz im Archiv-Ordner ist.
- Bei jeder Verbindung erscheint ein Protokolleintrag mit der Anzahl archivierter Dateien.
- **Fehler** (z. B. zu wenig Speicherplatz, Archiv-Ordner nicht beschreibbar): Es wird nichts gelöscht, bei den
  betroffenen Verbindungen erscheint ein Eintrag mit Status „Fehler“ im Protokoll (zählt auch im Dashboard unter
  „Fehler (24 h)“). Der Scheduler versucht es dann jeden Tag um 02:30 erneut, bis es klappt. Nach dem Freiräumen
  kannst du es auch sofort von Hand anstoßen (siehe unten).

Von Hand (z. B. zum Ausprobieren):

```bash
docker exec -it -u www-data edi-worker php bin/console app:save:archive --dry-run   # nur anzeigen
docker exec -it -u www-data edi-worker php bin/console app:save:archive             # jetzt archivieren
docker exec -it -u www-data edi-worker php bin/console app:save:archive --days=60   # andere Frist
```

Archiv ansehen bzw. entpacken: `tar -tzf datei.tar.gz` bzw. `tar -xzf datei.tar.gz -C /ziel`.

### Optionale Einstellungen

Alles hat sinnvolle Standardwerte. Wer etwas ändern will, setzt in Portainer unter *Environment variables*:

| Variable          | Bedeutung                                                         | Standard   |
|-------------------|-------------------------------------------------------------------|------------|
| `EDI_DATA_PATH`   | Host-Pfad des EDI-Laufwerks (darin `prod/` und `archiv/`)         | `/mnt/edi` |
| `HTTP_PORT`       | Port der Weboberfläche                                            | `8470`     |
| `ADMIN_PASSWORD`  | Start-Passwort des ersten Admins (nur beim 1. Start)              | zufällig   |
| `EDI_KEY`         | bestehenden `EDI_ENCRYPTION_KEY` übernehmen (nur beim 1. Start)   | zufällig   |
| `EDI_DATA_MARKER` | Datei, die im Laufwerk liegen muss (z. B. `.edi-volume`), sonst starten die Container nicht | – |
| `EDI_PROD_FOLDER` | Ordnername der Produktivdaten im EDI-Laufwerk                     | `prod`     |
| `EDI_ARCHIVE_FOLDER` | Ordnername der Archive im EDI-Laufwerk                         | `archiv`   |
| `EDI_SAVE_ARCHIVE_DAYS` | save-Dateien älter als X Tage monatlich archivieren (0 = aus) | `30` |
| `EDI_LOG_RETENTION_DAYS` | Protokoll in der DB nach X Tagen löschen (nur bereits archivierte Einträge) | `90` |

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
docker compose up -d --build                            # nach Code-Änderungen neu bauen (inkl. Migrationen)
docker compose run --rm init-db                         # Migrationen von Hand erneut ausführen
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
| `EDI_DATA_DIR`           | Basisverzeichnis für alle Root-Verzeichnisse (Docker: `/data/edi/prod`) |
| `EDI_ARCHIVE_DIR`        | Ablage der monatlichen save-Archive (Docker: `/data/edi/archiv`)   |
| `EDI_PROD_FOLDER`, `EDI_ARCHIVE_FOLDER` | nur Docker: Ordnernamen unter `/data/edi`, daraus werden `EDI_DATA_DIR` und `EDI_ARCHIVE_DIR` gebildet (Standard `prod`, `archiv`) |
| `EDI_SAVE_ARCHIVE_DAYS`  | save-Dateien älter als X Tage archivieren (Standard 30, 0 = aus)   |
| `EDI_ENCRYPTION_KEY`     | Schlüssel für die Verschlüsselung der Zugangsdaten und MFA-Geheimnisse (nicht ändern, sobald Daten gespeichert sind) |
| `EDI_MIN_FILE_AGE`       | Mindestalter ausgehender Dateien in Sekunden (Standard 5)          |
| `EDI_LOG_RETENTION_DAYS` | Übertragungsprotokoll in der DB nach X Tagen löschen (Standard 90, 0 = nie); nur bereits archivierte Einträge |
| `ADMIN_USER`, `ADMIN_PASSWORD_HASH` | Name und Passwort-Hash des ersten Admins (nur solange noch kein Benutzer existiert) |
| `LOCK_DSN`               | Lock-Store; in Docker PostgreSQL-Advisory-Locks                    |

Zusätzlich schreibt der Monolog-Kanal `edi` ein rotierendes Protokoll nach `var/log/edi.log`.

## Unterstützen

Dir gefällt das Projekt und es spart dir Arbeit? Über eine kleine Spende freue ich mich sehr:

[![Spenden mit PayPal](https://img.shields.io/badge/Spenden-PayPal-00457C?logo=paypal&logoColor=white&style=for-the-badge)](https://paypal.me/frpi)

Vielen Dank! ❤️
