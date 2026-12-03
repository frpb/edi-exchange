<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261205000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MySQL-Basisschema (ersetzt die früheren, gemischten PostgreSQL/MySQL-Migrationen)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform, 'Diese Migration ist für MySQL/MariaDB geschrieben.');
        // Bestehende Datenbanken (z. B. lokale Entwicklung) haben das Schema bereits -> überspringen
        $this->skipIf($schema->hasTable('edi_connection'), 'Schema existiert bereits.');

        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE edi_connection (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT NOT NULL, host VARCHAR(255) NOT NULL, port INT NOT NULL, username VARCHAR(255) NOT NULL, auth_type VARCHAR(20) NOT NULL, password_encrypted LONGTEXT DEFAULT NULL, private_key_encrypted LONGTEXT DEFAULT NULL, private_key_passphrase_encrypted LONGTEXT DEFAULT NULL, host_key_fingerprint VARCHAR(255) DEFAULT NULL, root_directory VARCHAR(100) NOT NULL, remote_root_directory VARCHAR(255) NOT NULL, interval_minutes INT NOT NULL, timeout_seconds INT NOT NULL, last_run_at DATETIME DEFAULT NULL, last_status VARCHAR(20) DEFAULT NULL, last_message LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_834F4C205E237E06 (name), UNIQUE INDEX UNIQ_834F4C20F6A5EFD (root_directory), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE edi_directory (id INT AUTO_INCREMENT NOT NULL, direction VARCHAR(20) NOT NULL, remote_path VARCHAR(255) NOT NULL, local_path VARCHAR(255) NOT NULL, file_pattern VARCHAR(100) NOT NULL, remote_after_download VARCHAR(20) NOT NULL, upload_with_temp_name TINYINT NOT NULL, connection_id INT NOT NULL, INDEX IDX_F40B5DB4DD03F01 (connection_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE transfer_log (id INT AUTO_INCREMENT NOT NULL, direction VARCHAR(20) DEFAULT NULL, file_name VARCHAR(255) DEFAULT NULL, file_size INT DEFAULT NULL, status VARCHAR(20) NOT NULL, message LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, connection_id INT NOT NULL, INDEX idx_log_created (created_at), INDEX idx_log_connection_created (connection_id, created_at), INDEX idx_log_status_created (status, created_at), INDEX idx_log_direction_created (direction, created_at), INDEX IDX_A2D1CE67DD03F01 (connection_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE messenger_messages (id BIGINT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, headers LONGTEXT NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id), PRIMARY KEY (id))');
        $this->addSql('ALTER TABLE edi_directory ADD CONSTRAINT FK_F40B5DB4DD03F01 FOREIGN KEY (connection_id) REFERENCES edi_connection (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE transfer_log ADD CONSTRAINT FK_A2D1CE67DD03F01 FOREIGN KEY (connection_id) REFERENCES edi_connection (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE edi_directory DROP FOREIGN KEY FK_F40B5DB4DD03F01');
        $this->addSql('ALTER TABLE transfer_log DROP FOREIGN KEY FK_A2D1CE67DD03F01');
        $this->addSql('DROP TABLE edi_connection');
        $this->addSql('DROP TABLE edi_directory');
        $this->addSql('DROP TABLE transfer_log');
        $this->addSql('DROP TABLE messenger_messages');
    }
}
