<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Verbindungen: Debug-Protokoll (Läufe ohne Dateiübertragung protokollieren), Standard aus';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE edi_connection ADD debug_log TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE edi_connection DROP debug_log');
    }
}
