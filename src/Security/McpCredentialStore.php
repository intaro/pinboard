<?php

declare(strict_types=1);

namespace App\Security;

use Doctrine\DBAL\Connection;

/** Persists credential verifiers; plaintext secrets are returned only on creation. */
final class McpCredentialStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $secret
    ) {
    }

    /** @param non-empty-list<non-empty-string> $sites */
    public function create(string $source, string $ownerId, string $generation, string $epoch, string $label, array $sites, \DateTimeImmutable $expiresAt): string
    {
        if (strlen($this->secret) < 32) {
            throw new \LogicException('MCP_CREDENTIAL_SECRET must contain at least 32 bytes.');
        }
        $id = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));
        $this->connection->insert('mcp_credential', [
            'id' => $id,
            'secret_digest' => $this->digest($secret),
            'owner_source' => $source,
            'owner_id' => $ownerId,
            'owner_generation' => $generation,
            'authorization_epoch' => $epoch,
            'label' => $label,
            'allowed_sites' => json_encode($sites, JSON_THROW_ON_ERROR),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'expires_at' => $expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);

        return $id . '.' . $secret;
    }

    /** @return array<string, mixed>|null */
    public function findValid(string $token): ?array
    {
        if (strlen($this->secret) < 32 || !preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/', $token, $matches)) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM mcp_credential WHERE id = ? AND revoked_at IS NULL AND expires_at > ?',
            [$matches[1], gmdate('Y-m-d H:i:s')]
        );
        if ($row === false || !is_string($row['secret_digest']) || !hash_equals($row['secret_digest'], $this->digest($matches[2]))) {
            return null;
        }

        return $row;
    }

    public function revoke(string $id, string $source, string $ownerId, string $generation): void
    {
        $this->connection->executeStatement(
            'UPDATE mcp_credential SET revoked_at = ? WHERE id = ? AND owner_source = ? AND owner_id = ? AND owner_generation = ? AND revoked_at IS NULL',
            [gmdate('Y-m-d H:i:s'), $id, $source, $ownerId, $generation]
        );
    }

    private function digest(string $secret): string
    {
        return hash_hmac('sha256', $secret, $this->secret);
    }
}
