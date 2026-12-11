<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Yaml\Yaml;

class FileUserStorage
{
    private readonly string $resolvedFilePath;

    public function __construct(string $projectDir, string $filePath)
    {
        $this->resolvedFilePath = $this->resolvePath($projectDir, $filePath);
    }

    public function getFilePath(): string
    {
        return $this->resolvedFilePath;
    }

    /** @return array<string, mixed> */
    public function loadUsers(): array
    {
        $data = $this->loadRawConfig();
        $secure = $data['secure'] ?? null;

        if (!\is_array($secure)) {
            return [];
        }

        return self::asStringKeyedArray($secure['users'] ?? null);
    }

    /** @param list<string> $roles */
    public function upsertUser(string $identifier, string $hashedPassword, array $roles = ['ROLE_USER'], ?string $hosts = null): void
    {
        $data = $this->loadRawConfig();
        $secure = isset($data['secure']) && \is_array($data['secure']) ? $data['secure'] : [];
        $users = isset($secure['users']) && \is_array($secure['users']) ? $secure['users'] : [];

        $record = [
            'password' => $hashedPassword,
            'roles' => array_values(array_unique(array_filter(array_map('trim', $roles)))),
        ];

        if ($record['roles'] === []) {
            $record['roles'] = ['ROLE_USER'];
        }

        $existing = $users[$identifier] ?? null;
        if (is_array($existing) && is_string($existing['mcp_generation'] ?? null)) {
            $record['mcp_generation'] = $existing['mcp_generation'];
        }

        if ($hosts !== null && $hosts !== '') {
            $record['hosts'] = $hosts;
        }

        $users[$identifier] = $record;
        $secure['enable'] = (bool)($secure['enable'] ?? true);
        $secure['users'] = $users;
        $data['secure'] = $secure;

        $this->saveRawConfig($data);
    }

    public function getMcpGeneration(string $identifier): ?string
    {
        return self::findMcpGeneration($this->loadUsers(), $identifier);
    }

    /** @param array<string, mixed> $users */
    public static function findMcpGeneration(array $users, string $identifier): ?string
    {
        $row = $users[$identifier] ?? null;
        if (!is_array($row) || !is_string($row['mcp_generation'] ?? null)) {
            return null;
        }
        $generation = $row['mcp_generation'];
        if (!preg_match('/\A[a-f0-9]{64}\z/', $generation)) {
            return null;
        }
        foreach ($users as $key => $candidate) {
            if ($key !== $identifier && is_array($candidate) && ($candidate['mcp_generation'] ?? null) === $generation) {
                return null;
            }
        }

        return $generation;
    }

    /** Initialize missing MCP identity generations in the existing user file. */
    public function initializeMcpGenerations(): int
    {
        if (!is_file($this->resolvedFilePath)) {
            throw new \RuntimeException('User file does not exist.');
        }
        if (is_link($this->resolvedFilePath)) {
            throw new \RuntimeException('Initialize MCP identities on the real user file, not a symbolic link.');
        }
        $original = file_get_contents($this->resolvedFilePath);
        if ($original === false) {
            throw new \RuntimeException('Cannot read user file.');
        }
        if (preg_match('/(^|\s)#/m', $original)) {
            throw new \RuntimeException('The user file may contain comments. Add MCP generations manually to preserve them.');
        }
        $data = self::asStringKeyedArray(Yaml::parse($original));
        $secure = $data['secure'] ?? null;
        if (!is_array($secure) || !is_array($secure['users'] ?? null)) {
            throw new \RuntimeException('User file does not contain a user collection.');
        }
        $users = $secure['users'];
        $seen = [];
        foreach ($users as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Invalid user record.');
            }
            $generation = $row['mcp_generation'] ?? null;
            if ($generation === null) {
                continue;
            }
            if (!is_string($generation) || !preg_match('/\A[a-f0-9]{64}\z/', $generation) || isset($seen[$generation])) {
                throw new \RuntimeException('Invalid or duplicate MCP user generation.');
            }
            $seen[$generation] = true;
        }
        $count = 0;
        foreach ($users as $key => $row) {
            if (!isset($row['mcp_generation'])) {
                $users[$key]['mcp_generation'] = bin2hex(random_bytes(32));
                ++$count;
            }
        }
        if ($count > 0) {
            $secure['users'] = $users;
            $data['secure'] = $secure;
            $this->saveInitializedConfig($data, $original);
        }

        return $count;
    }

    /** @param array<string, mixed> $users */
    public function replaceUsers(array $users): void
    {
        $data = $this->loadRawConfig();
        $secure = isset($data['secure']) && \is_array($data['secure']) ? $data['secure'] : [];
        $secure['enable'] = (bool)($secure['enable'] ?? true);
        $secure['users'] = $users;
        $data['secure'] = $secure;

        $this->saveRawConfig($data);
    }

    /** @return array<string, mixed> */
    private function loadRawConfig(): array
    {
        if (!\is_file($this->resolvedFilePath)) {
            return [];
        }

        return self::asStringKeyedArray(Yaml::parseFile($this->resolvedFilePath));
    }

    /** @return array<string, mixed> */
    private static function asStringKeyedArray(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $k => $v) {
            if (\is_string($k)) {
                $result[$k] = $v;
            }
        }
        return $result;
    }

    /** @param array<string, mixed> $data */
    private function saveRawConfig(array $data): void
    {
        $dir = \dirname($this->resolvedFilePath);
        if (!\is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $yaml = Yaml::dump($data, 6, 4);
        if (@file_put_contents($this->resolvedFilePath, $yaml) === false) {
            throw new \RuntimeException(\sprintf('Failed to write users file "%s".', $this->resolvedFilePath));
        }
    }

    /** @param array<string, mixed> $data */
    private function saveInitializedConfig(array $data, string $original): void
    {
        $stat = stat($this->resolvedFilePath);
        if ($stat === false || $stat['nlink'] !== 1) {
            throw new \RuntimeException('Cannot safely replace the user file.');
        }
        $temporary = tempnam(dirname($this->resolvedFilePath), '.pinboard-users-');
        if ($temporary === false) {
            throw new \RuntimeException('Cannot create a temporary user file.');
        }
        try {
            $yaml = Yaml::dump($data, 6, 4);
            if (file_put_contents($temporary, $yaml, LOCK_EX) !== strlen($yaml)
                || !chmod($temporary, $stat['mode'] & 0777)) {
                throw new \RuntimeException('Cannot write a complete temporary user file.');
            }
            $temporaryStat = stat($temporary);
            if ($temporaryStat === false
                || ($temporaryStat['uid'] !== $stat['uid'] && !chown($temporary, $stat['uid']))
                || ($temporaryStat['gid'] !== $stat['gid'] && !chgrp($temporary, $stat['gid']))) {
                throw new \RuntimeException('Cannot preserve the user file owner and group.');
            }
            if (file_get_contents($this->resolvedFilePath) !== $original) {
                throw new \RuntimeException('User file changed during initialization; retry.');
            }
            if (!rename($temporary, $this->resolvedFilePath)) {
                throw new \RuntimeException('Cannot replace user file. Update the configuration on its source filesystem.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function resolvePath(string $projectDir, string $filePath): string
    {
        if ($filePath === '') {
            return $projectDir . '/config/parameters.yml';
        }

        if (str_starts_with($filePath, '/')) {
            return $filePath;
        }

        return rtrim($projectDir, '/') . '/' . ltrim($filePath, '/');
    }
}
