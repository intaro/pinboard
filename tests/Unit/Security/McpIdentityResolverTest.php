<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Repository\UserRepository;
use App\Security\FileUserStorage;
use App\Security\McpAuthorizationEpoch;
use App\Security\McpCredentialStore;
use App\Security\McpIdentityResolver;
use App\Security\SwitchableUserProvider;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class McpIdentityResolverTest extends TestCase
{
    public function testFileIdentityChecksGenerationEpochAndCurrentSiteAccess(): void
    {
        $directory = sys_get_temp_dir() . '/mcp-users-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory . '/users.yaml';
        try {
            $storage = new FileUserStorage($directory, 'users.yaml');
            $storage->upsertUser('user', 'password', ['ROLE_USER'], '^site-a$');
            $storage->initializeMcpGenerations();
            $generation = $storage->getMcpGeneration('user');
            self::assertNotNull($generation);
            $secret = str_repeat('s', 32);
            $tokenSecret = str_repeat('a', 64);
            $token = str_repeat('b', 32) . '.' . $tokenSecret;
            $connection = $this->createStub(Connection::class);
            $connection->method('fetchAssociative')->willReturn([
                'id' => str_repeat('b', 32),
                'secret_digest' => hash_hmac('sha256', $tokenSecret, $secret),
                'owner_source' => 'file',
                'owner_id' => 'user',
                'owner_generation' => $generation,
                'authorization_epoch' => str_repeat('c', 64),
                'allowed_sites' => '["site-a","site-b"]',
            ]);
            $connection->method('fetchOne')->willReturn(str_repeat('c', 64));
            $users = $this->createStub(UserRepository::class);
            $resolver = new McpIdentityResolver(
                new McpCredentialStore($connection, $secret),
                new SwitchableUserProvider($users, $storage, 'file'),
                $users,
                new McpAuthorizationEpoch($connection),
                'file',
            );
            $identity = $resolver->resolve($token);
            self::assertNotNull($identity);
            self::assertSame(['site-a'], $identity->sites);
            $storage->replaceUsers(['user' => ['password' => 'password']]);
            self::assertNull($resolver->resolve($token));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
