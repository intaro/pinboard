<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Utils\Utils;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\User\UserInterface;

final class McpCredentialManager
{
    private readonly string $source;

    public function __construct(
        private readonly Connection $connection,
        private readonly McpCredentialStore $credentials,
        private readonly FileUserStorage $fileUsers,
        private readonly McpAuthorizationEpoch $authorizationEpoch,
        string $source,
    ) {
        $source = strtolower(trim($source));
        $this->source = in_array($source, ['file', 'db'], true) ? $source : 'file';
    }

    /** @param list<string> $sites */
    public function issue(UserInterface $user, string $label, array $sites): string
    {
        [$ownerId, $generation] = $this->owner($user);
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 128 || $sites === [] || count($sites) > 100) {
            throw new \InvalidArgumentException('Enter a label and select up to 100 sites.');
        }
        foreach ($sites as $site) {
            if ($site === '' || strlen($site) > 64 || preg_match('/[\x00-\x1f\x7f]/', $site)
                || !Utils::userCanAccessServer($user, $site)) {
                throw new \InvalidArgumentException('One or more sites are not accessible.');
            }
        }
        $sites = array_values(array_unique($sites));
        $this->connection->beginTransaction();
        try {
            $epoch = $this->authorizationEpoch->synchronizeSource($this->source);
            $active = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM mcp_credential WHERE owner_source = ? AND owner_id = ? AND owner_generation = ? AND authorization_epoch = ? AND revoked_at IS NULL AND expires_at > ?',
                [$this->source, $ownerId, $generation, $epoch, gmdate('Y-m-d H:i:s')]
            );
            if (!is_numeric($active) || (int) $active >= 10) {
                throw new \InvalidArgumentException('The active MCP credential limit has been reached.');
            }
            $token = $this->credentials->create(
                $this->source,
                $ownerId,
                $generation,
                $epoch,
                $label,
                $sites,
                new \DateTimeImmutable('+30 days', new \DateTimeZone('UTC'))
            );
            $this->connection->commit();

            return $token;
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }

    /** @return list<array<string, mixed>> */
    public function list(UserInterface $user): array
    {
        [$ownerId, $generation] = $this->owner($user);

        return $this->connection->fetchAllAssociative(
            'SELECT id, label, allowed_sites, created_at, expires_at, revoked_at, last_used_at FROM mcp_credential WHERE owner_source = ? AND owner_id = ? AND owner_generation = ? ORDER BY created_at DESC LIMIT 100',
            [$this->source, $ownerId, $generation]
        );
    }

    public function revoke(UserInterface $user, string $id): void
    {
        [$ownerId, $generation] = $this->owner($user);
        $this->credentials->revoke($id, $this->source, $ownerId, $generation);
    }

    /** @return array{non-empty-string, non-empty-string} */
    private function owner(UserInterface $user): array
    {
        if ($this->source === 'db' && $user instanceof User && $user->getId() !== null) {
            $id = (string) $user->getId();

            return [$id, $id];
        }
        if ($this->source === 'file' && $user instanceof FileUser) {
            $generation = $this->fileUsers->getMcpGeneration($user->getUserIdentifier());
            if ($generation !== null && $generation !== '' && $user->getMcpGeneration() === $generation) {
                return [$user->getUserIdentifier(), $generation];
            }
        }

        throw new McpIdentityUnavailableException('MCP identity is unavailable. Ask an administrator to initialize file user identities.');
    }
}
