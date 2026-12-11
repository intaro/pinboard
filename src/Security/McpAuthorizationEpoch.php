<?php

declare(strict_types=1);

namespace App\Security;

use Doctrine\DBAL\Connection;

final class McpAuthorizationEpoch
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function rotateIfInitialized(): void
    {
        if (!$this->connection->createSchemaManager()->tablesExist(['mcp_authorization_epoch'])) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE mcp_authorization_epoch SET epoch = ? WHERE id = 1',
            [bin2hex(random_bytes(32))]
        );
    }

    public function synchronizeSource(string $source): string
    {
        $this->connection->executeStatement(
            'INSERT IGNORE INTO mcp_authorization_epoch (id, epoch, active_source) VALUES (1, ?, ?)',
            [bin2hex(random_bytes(32)), $source]
        );
        $this->connection->executeStatement(
            'UPDATE mcp_authorization_epoch SET epoch = IF(active_source <=> ?, epoch, ?), active_source = ? WHERE id = 1',
            [$source, bin2hex(random_bytes(32)), $source]
        );
        $epoch = $this->connection->fetchOne('SELECT epoch FROM mcp_authorization_epoch WHERE id = 1');
        if (!is_string($epoch)) {
            throw new \RuntimeException('MCP authorization is unavailable.');
        }

        return $epoch;
    }
}
