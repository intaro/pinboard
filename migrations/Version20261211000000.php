<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211000000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function getDescription(): string
    {
        return 'Track the active MCP authentication source and invalidate credentials on changes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mcp_authorization_epoch ADD active_source VARCHAR(8) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mcp_authorization_epoch DROP active_source');
    }
}
