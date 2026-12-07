<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Verzeichnisse: Option "Dateien überschreiben" (Standard an) und Priorität für die Übertragungsreihenfolge';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE edi_directory ADD overwrite_existing TINYINT DEFAULT 1 NOT NULL, ADD priority INT DEFAULT 10 NOT NULL');
        // Bisherige Reihenfolge beibehalten: erst eingehend (10), dann ausgehend (20)
        $this->addSql("UPDATE edi_directory SET priority = 20 WHERE direction = 'outbound'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE edi_directory DROP overwrite_existing, DROP priority');
    }
}
