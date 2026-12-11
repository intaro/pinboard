<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind MCP sessions to credentials and compare file user identifiers exactly';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mcp_credential MODIFY owner_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
        $this->addSql('CREATE TABLE mcp_session (session_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, credential_id CHAR(32) NOT NULL, expires_at DATETIME NOT NULL, PRIMARY KEY(session_id), INDEX idx_mcp_session_expiry (expires_at)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE mcp_session');
        $this->addSql('ALTER TABLE mcp_credential MODIFY owner_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
    }
}
