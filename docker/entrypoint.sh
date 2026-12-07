#!/bin/sh
# Entrypoint für alle App-Container (init, init-db, web, worker, scheduler).
# Zugangsdaten werden beim allerersten Start automatisch erzeugt und im Volume /secrets abgelegt,
# damit der Stack ohne jede Konfiguration startet.
set -e

SECRETS_DIR=/secrets
EDI_DIR="${EDI_DATA_DIR:-/data/edi}"

rand() { php -r 'echo bin2hex(random_bytes('"${1:-24}"'));'; }

# ---------------------------------------------------------------------------------------------
# "init-secrets": läuft einmalig vor der Datenbank und erzeugt fehlende Secrets
# ---------------------------------------------------------------------------------------------
init_secrets() {
    mkdir -p "$SECRETS_DIR"
    cd "$SECRETS_DIR"

    [ -s mysql_password ]      || rand > mysql_password
    [ -s mysql_root_password ] || rand > mysql_root_password
    chmod 644 mysql_password mysql_root_password   # muss für den MySQL-Container lesbar sein

    if [ ! -s app.env ]; then
        {
            echo "APP_SECRET='$(rand 32)'"
            # EDI_KEY erlaubt, beim ersten Start einen bestehenden Schlüssel zu übernehmen
            echo "EDI_ENCRYPTION_KEY='${EDI_KEY:-$(rand 32)}'"
        } > app.env
        echo "Neue Schlüssel erzeugt."
    fi

    if [ ! -s admin_password_hash ]; then
        if [ -n "$ADMIN_PASSWORD" ]; then
            pw="$ADMIN_PASSWORD"
        else
            pw="$(rand 8)"
            echo "$pw" > admin_password.txt
        fi
        php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT);' "$pw" > admin_password_hash
        echo "==============================================================="
        echo " Login für die Weboberfläche:  Benutzer: admin"
        [ -n "$ADMIN_PASSWORD" ] && echo " Passwort: (aus ADMIN_PASSWORD)" || echo " Passwort: $pw"
        echo "==============================================================="
    fi

    # runtime.env: komplette Laufzeit-Konfiguration. Im Image ist .env.local ein Link auf diese Datei,
    # damit auch "docker exec edi-web php bin/console ..." die richtige Datenbank usw. kennt.
    db_pass="$(cat mysql_password)"
    db_base="mysql://edi:${db_pass}@database:3306/edi_server"
    {
        echo "# Automatisch erzeugt vom init-Container – nicht von Hand bearbeiten."
        cat app.env
        echo "ADMIN_PASSWORD_HASH='$(cat admin_password_hash)'"
        echo "DATABASE_URL='${db_base}?serverVersion=8.4.0&charset=utf8mb4'"
        echo "LOCK_DSN='${db_base}?serverVersion=8.4.0'"
    } > runtime.env

    chown root:www-data app.env admin_password_hash runtime.env
    chmod 640 app.env admin_password_hash runtime.env
    [ -f admin_password.txt ] && chown root:www-data admin_password.txt && chmod 640 admin_password.txt
    exit 0
}

[ "$1" = "init-secrets" ] && init_secrets

# ---------------------------------------------------------------------------------------------
# Secrets laden und Umgebung zusammenbauen
# ---------------------------------------------------------------------------------------------
if [ ! -s "$SECRETS_DIR/app.env" ]; then
    echo "FEHLER: $SECRETS_DIR/app.env fehlt – ist der init-Container gelaufen?" >&2
    exit 1
fi
set -a
. "$SECRETS_DIR/app.env"
set +a

# Passwort-Hash für den ersten Admin (wird nur genutzt, solange noch kein Benutzer in der DB existiert).
# ADMIN_PASSWORD (Portainer) hat Vorrang vor dem erzeugten Passwort.
if [ -n "$ADMIN_PASSWORD" ]; then
    ADMIN_PASSWORD_HASH="$(php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT);' "$ADMIN_PASSWORD")"
else
    ADMIN_PASSWORD_HASH="$(cat "$SECRETS_DIR/admin_password_hash")"
fi
export ADMIN_PASSWORD_HASH
unset ADMIN_PASSWORD

DB_PASS="$(cat "$SECRETS_DIR/mysql_password")"
DB_BASE="mysql://edi:${DB_PASS}@database:3306/edi_server"
export DATABASE_URL="${DB_BASE}?serverVersion=8.4.0&charset=utf8mb4"
export LOCK_DSN="${DB_BASE}?serverVersion=8.4.0"

check_edi_dir() {
    if [ ! -d "$EDI_DIR" ]; then
        echo "FEHLER: EDI-Datenverzeichnis $EDI_DIR fehlt (Laufwerk nicht eingebunden?)." >&2
        exit 1
    fi
    # Optionaler Schutz: Ist EDI_DATA_MARKER gesetzt, muss diese Datei im Laufwerk liegen.
    if [ -n "$EDI_DATA_MARKER" ] && [ ! -f "$EDI_DIR/$EDI_DATA_MARKER" ]; then
        echo "FEHLER: Markierungsdatei $EDI_DIR/$EDI_DATA_MARKER fehlt – ist das EDI-Laufwerk eingebunden?" >&2
        exit 1
    fi
}

wait_for_db() {
    echo "Warte auf Datenbank ..."
    until php bin/console dbal:run-sql -q "SELECT 1" >/dev/null 2>&1; do sleep 2; done
}

# ---------------------------------------------------------------------------------------------
# "init-db": läuft einmalig nach dem Start der Datenbank, vor web/worker/scheduler
# ---------------------------------------------------------------------------------------------
init_db() {
    wait_for_db
    echo "Führe Datenbank-Migrationen aus ..."
    php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
    php bin/console messenger:setup-transports --no-interaction
    # Ersten Admin anlegen, solange die Benutzertabelle leer ist
    php bin/console app:user:ensure-admin --no-interaction
    echo "Datenbank ist aktuell."
    exit 0
}

case "$1" in
    init-db)
        init_db
        ;;
    apache2-foreground)
        check_edi_dir
        wait_for_db
        chown -R www-data:www-data var
        chown www-data:www-data "$EDI_DIR" || true
        ;;
    php)
        # Worker / Scheduler: Migrationen hat init-db bereits ausgeführt (depends_on in docker-compose.yml).
        # Die Prüfung bleibt als Absicherung, z. B. bei einem einzelnen "docker compose restart worker".
        check_edi_dir
        wait_for_db
        until php bin/console doctrine:migrations:up-to-date -q >/dev/null 2>&1; do
            echo "Warte auf Datenbank-Migrationen (Container init-db) ..."
            sleep 5
        done
        ;;
esac

exec docker-php-entrypoint "$@"
