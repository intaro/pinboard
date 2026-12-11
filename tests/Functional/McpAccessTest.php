<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\FileUserStorage;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class McpAccessTest extends WebTestCase
{
    public function testAnonymousMcpRequestReceivesBearerChallenge(): void
    {
        $oldEnv = $_ENV;
        $oldServer = $_SERVER;
        $_ENV['APP_AUTH_USER_SOURCE'] = $_SERVER['APP_AUTH_USER_SOURCE'] = 'file';
        $_ENV['APP_AUTH_USERS_FILE'] = $_SERVER['APP_AUTH_USERS_FILE'] = sys_get_temp_dir() . '/pinboard-mcp-missing-users.yaml';
        try {
            $client = static::createClient();
            $client->enableProfiler();
            $client->request('POST', '/mcp', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
            ], content: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');

            self::assertResponseStatusCodeSame(401);
            self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
            self::assertNull($client->getResponse()->headers->get('X-Debug-Token'));
        } finally {
            self::ensureKernelShutdown();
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
    public function testValidBearerCanInitializeMcp(): void
    {
        $usersFile = sys_get_temp_dir() . '/pinboard-mcp-' . bin2hex(random_bytes(8)) . '.yaml';
        $oldEnv = $_ENV;
        $oldServer = $_SERVER;
        $_ENV['APP_AUTH_USER_SOURCE'] = $_SERVER['APP_AUTH_USER_SOURCE'] = 'file';
        $_ENV['APP_AUTH_USERS_FILE'] = $_SERVER['APP_AUTH_USERS_FILE'] = $usersFile;
        $_ENV['APP_MCP_ENABLED'] = $_SERVER['APP_MCP_ENABLED'] = '1';
        $_ENV['MCP_CREDENTIAL_SECRET'] = $_SERVER['MCP_CREDENTIAL_SECRET'] = str_repeat('s', 32);

        try {
            $client = static::createClient();
            $client->disableReboot();
            $storage = static::getContainer()->get(FileUserStorage::class);
            self::assertInstanceOf(FileUserStorage::class, $storage);
            $storage->upsertUser('agent-user', 'password', ['ROLE_USER'], '^site-a$');
            $storage->initializeMcpGenerations();
            $generation = $storage->getMcpGeneration('agent-user');
            self::assertNotNull($generation);

            $tokenSecret = str_repeat('a', 64);
            $tokenId = str_repeat('b', 32);
            $connection = $this->createStub(Connection::class);
            $connection->method('fetchAssociative')->willReturn([
                'id' => $tokenId,
                'secret_digest' => hash_hmac('sha256', $tokenSecret, str_repeat('s', 32)),
                'owner_source' => 'file',
                'owner_id' => 'agent-user',
                'owner_generation' => $generation,
                'authorization_epoch' => str_repeat('c', 64),
                'allowed_sites' => '["site-a"]',
            ]);
            $connection->method('fetchOne')->willReturnOnConsecutiveCalls(str_repeat('c', 64), str_repeat('c', 64), $tokenId, str_repeat('c', 64), str_repeat('d', 32), str_repeat('c', 64));
            static::getContainer()->set(Connection::class, $connection);
            $client->request('POST', '/mcp', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $tokenId . '.' . $tokenSecret,
                'HTTP_HOST' => 'localhost',
            ], content: '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"test","version":"1"}}}');
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
            self::assertStringContainsString('"protocolVersion"', (string) $client->getResponse()->getContent());
            $sessionId = $client->getResponse()->headers->get('Mcp-Session-Id');
            self::assertNotNull($sessionId);
            $client->request('POST', '/mcp', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $tokenId . '.' . $tokenSecret,
                'HTTP_MCP_SESSION_ID' => $sessionId,
                'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25',
                'HTTP_HOST' => 'localhost',
            ], content: '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('pinboard_list_live_requests', (string) $client->getResponse()->getContent());
            $client->request('POST', '/mcp', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $tokenId . '.' . $tokenSecret,
                'HTTP_MCP_SESSION_ID' => $sessionId,
                'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25',
                'HTTP_HOST' => 'localhost',
            ], content: '{"jsonrpc":"2.0","id":3,"method":"tools/list","params":{}}');
            self::assertResponseStatusCodeSame(401);

            $client->request('POST', '/mcp', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $tokenId . '.' . $tokenSecret,
                'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
                'HTTP_MCP_METHOD' => 'tools/list',
                'HTTP_HOST' => 'localhost',
            ], content: '{"jsonrpc":"2.0","id":4,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{},"io.modelcontextprotocol/clientInfo":{"name":"test","version":"1"}}}}');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('pinboard_list_sites', (string) $client->getResponse()->getContent());
            self::assertNull($client->getResponse()->headers->get('Mcp-Session-Id'));
        } finally {
            self::ensureKernelShutdown();
            if (is_file($usersFile)) {
                unlink($usersFile);
            }
            foreach (['APP_AUTH_USER_SOURCE', 'APP_AUTH_USERS_FILE', 'APP_MCP_ENABLED', 'MCP_CREDENTIAL_SECRET'] as $name) {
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
