<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\FileUserStorage;
use App\Security\LegacyMessageDigestPasswordHasher;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class LoginCsrfTest extends WebTestCase
{
    public function testLoginRequiresSessionCsrfTokenAndPreservesSession(): void
    {
        $usersFile = sys_get_temp_dir() . '/pinboard-login-' . bin2hex(random_bytes(8)) . '.yaml';
        $oldEnv = $_ENV;
        $oldServer = $_SERVER;
        $_ENV['APP_AUTH_USER_SOURCE'] = $_SERVER['APP_AUTH_USER_SOURCE'] = 'file';
        $_ENV['APP_AUTH_USERS_FILE'] = $_SERVER['APP_AUTH_USERS_FILE'] = $usersFile;

        try {
            $client = static::createClient();
            $storage = static::getContainer()->get(FileUserStorage::class);
            self::assertInstanceOf(FileUserStorage::class, $storage);
            $storage->upsertUser('admin@example.com', (new LegacyMessageDigestPasswordHasher())->hash('password'), ['ROLE_ADMIN'], null);

            $crawler = $client->request('GET', '/login');
            self::assertResponseIsSuccessful();
            $form = $crawler->selectButton('Sign in')->form([
                'email' => 'admin@example.com',
                'password' => 'password',
                '_csrf_token' => 'invalid',
            ]);
            $client->submit($form);
            self::assertResponseRedirects('/login');
            $client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', 'Invalid CSRF token');

            $crawler = $client->request('GET', '/login');
            $client->submit($crawler->selectButton('Sign in')->form([
                'email' => 'admin@example.com',
                'password' => 'password',
            ]));
            self::assertResponseRedirects('/');
            $client->request('GET', '/login');
            self::assertSelectorTextContains('.alert-info', 'admin@example.com');
        } finally {
            self::ensureKernelShutdown();
            if (is_file($usersFile)) {
                unlink($usersFile);
            }
            foreach (['APP_AUTH_USER_SOURCE', 'APP_AUTH_USERS_FILE'] as $name) {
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
