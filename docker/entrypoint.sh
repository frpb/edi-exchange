#!/bin/sh
# Entrypoint für alle App-Container (init, web, worker, scheduler).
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

    chown root:www-data app.env admin_password_hash
    chmod 640 app.env admin_password_hash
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

# Optional: Admin-Passwort per Umgebungsvariable (Portainer) überschreiben
if [ -n "$ADMIN_PASSWORD" ]; then
    ADMIN_PASSWORD_HASH="$(php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT);' "$ADMIN_PASSWORD")"
else
    ADMIN_PASSWORD_HASH="$(cat "$SECRETS_DIR/admin_password_hash")"
fi
export ADMIN_PASSWORD_HASH
unset ADMIN_PASSWORD

DB_PASS="$(cat "$SECRETS_DIR/mysql_password")"
DB_BASE="mysql://${MYSQL_USER:-edi}:${DB_PASS}@${DB_HOST:-database}:3306/${MYSQL_DATABASE:-edi_server}"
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

case "$1" in
    apache2-foreground)
        check_edi_dir
        wait_for_db
        php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
        php bin/console messenger:setup-transports --no-interaction
        chown -R www-data:www-data var
        chown www-data:www-data "$EDI_DIR" || true
        ;;
    php)
        # Worker / Scheduler: warten, bis der Web-Container die Migrationen ausgeführt hat
        check_edi_dir
        wait_for_db
        until php bin/console doctrine:migrations:up-to-date -q >/dev/null 2>&1; do sleep 2; done
        ;;
esac

exec docker-php-entrypoint "$@"
