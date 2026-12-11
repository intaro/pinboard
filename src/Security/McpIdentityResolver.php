<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Utils\Utils;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

final class McpIdentityResolver
{
    private readonly string $source;

    public function __construct(
        private readonly McpCredentialStore $credentials,
        private readonly SwitchableUserProvider $provider,
        private readonly UserRepository $users,
        private readonly McpAuthorizationEpoch $authorizationEpoch,
        string $source,
    ) {
        $source = strtolower(trim($source));
        $this->source = in_array($source, ['file', 'db'], true) ? $source : 'file';
    }

    public function resolve(string $token): ?McpIdentity
    {
        $row = $this->credentials->findValid($token);
        if ($row === null || !is_string($row['id'] ?? null) || !is_string($row['owner_id'] ?? null)
            || !is_string($row['owner_generation'] ?? null) || !is_string($row['authorization_epoch'] ?? null)
            || !is_string($row['allowed_sites'] ?? null)) {
            return null;
        }
        $epoch = $this->authorizationEpoch->synchronizeSource($this->source);
        if (($row['owner_source'] ?? null) !== $this->source || !hash_equals($epoch, $row['authorization_epoch'])) {
            return null;
        }
        if ($this->source === 'db') {
            if (!ctype_digit($row['owner_id'])) {
                return null;
            }
            $user = $this->users->find($row['owner_id']);
            if (!$user instanceof User || $row['owner_generation'] !== $row['owner_id']) {
                return null;
            }
        } else {
            try {
                $user = $this->provider->loadUserByIdentifier($row['owner_id']);
            } catch (UserNotFoundException) {
                return null;
            }
            if (!$user instanceof FileUser || $user->getUserIdentifier() !== $row['owner_id']) {
                return null;
            }
            $generation = $user->getMcpGeneration();
            if ($generation === null || !hash_equals($generation, $row['owner_generation'])) {
                return null;
            }
        }
        try {
            $rawSites = json_decode($row['allowed_sites'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($rawSites) || !array_is_list($rawSites) || $rawSites === []) {
            return null;
        }
        $sites = [];
        foreach ($rawSites as $site) {
            if (!is_string($site) || $site === '') {
                return null;
            }
            if (Utils::userCanAccessServer($user, $site)) {
                $sites[] = $site;
            }
        }
        if ($sites === []) {
            return null;
        }

        return new McpIdentity($user, $row['id'], $sites);
    }
}
