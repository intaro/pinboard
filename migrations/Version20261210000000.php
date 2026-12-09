<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store personal MCP credentials and authorization epochs';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mcp_authorization_epoch (id INT NOT NULL, epoch CHAR(64) NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE mcp_credential (id CHAR(32) NOT NULL, secret_digest CHAR(64) NOT NULL, owner_source VARCHAR(8) NOT NULL, owner_id VARCHAR(255) NOT NULL, owner_generation VARCHAR(64) NOT NULL, authorization_epoch CHAR(64) NOT NULL, label VARCHAR(128) NOT NULL, allowed_sites JSON NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, revoked_at DATETIME DEFAULT NULL, last_used_at DATETIME DEFAULT NULL, INDEX idx_mcp_owner (owner_source, owner_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE mcp_credential');
        $this->addSql('DROP TABLE mcp_authorization_epoch');
    }
}
