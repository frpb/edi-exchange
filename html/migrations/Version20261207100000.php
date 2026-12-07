<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Benutzer: Zwei-Faktor-Anmeldung (TOTP-Geheimnis verschlüsselt, Backup-Codes gehasht)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD totp_secret_encrypted LONGTEXT DEFAULT NULL, ADD mfa_enabled_at DATETIME DEFAULT NULL, ADD backup_codes JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP totp_secret_encrypted, DROP mfa_enabled_at, DROP backup_codes');
    }
}
