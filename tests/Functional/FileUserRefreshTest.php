<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\FileUserStorage;
use App\Security\LegacyMessageDigestPasswordHasher;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class FileUserRefreshTest extends WebTestCase
{
    public function testRecreatedAccountCannotReuseExistingSession(): void
    {
        $usersFile = sys_get_temp_dir() . '/pinboard-refresh-' . bin2hex(random_bytes(8)) . '.yaml';
        $oldEnv = $_ENV;
        $oldServer = $_SERVER;
        $_ENV['APP_AUTH_USER_SOURCE'] = $_SERVER['APP_AUTH_USER_SOURCE'] = 'file';
        $_ENV['APP_AUTH_USERS_FILE'] = $_SERVER['APP_AUTH_USERS_FILE'] = $usersFile;
        $_ENV['APP_MCP_ENABLED'] = $_SERVER['APP_MCP_ENABLED'] = '1';

        try {
            $client = static::createClient();
            $storage = static::getContainer()->get(FileUserStorage::class);
            self::assertInstanceOf(FileUserStorage::class, $storage);
            $password = (new LegacyMessageDigestPasswordHasher())->hash('password');
            $storage->upsertUser('test-user', $password);
            $storage->initializeMcpGenerations();
            $crawler = $client->request('GET', '/login');
            $client->submit($crawler->selectButton('Sign in')->form(['email' => 'test-user', 'password' => 'password']));
            self::assertResponseRedirects('/');

            $storage->replaceUsers(['test-user' => ['password' => $password, 'roles' => ['ROLE_USER']]]);
            $storage->initializeMcpGenerations();
            $client->request('GET', '/profile/mcp');
            self::assertResponseRedirects('/login');
        } finally {
            self::ensureKernelShutdown();
            if (is_file($usersFile)) {
                unlink($usersFile);
            }
            foreach (['APP_AUTH_USER_SOURCE', 'APP_AUTH_USERS_FILE', 'APP_MCP_ENABLED'] as $name) {
                if (array_key_exists($name, $oldEnv)) {
                    $_ENV[$name] = $oldEnv[$name];
                } else {
                    unset($_ENV[$name]);
                }
                if (array_key_exists($name, $oldServer)) {
                    $_SERVER[$name] = $oldServer[$name];
                } else {
                    unset($_SERVER[$name]);
                }
            }
        }
    }
}
