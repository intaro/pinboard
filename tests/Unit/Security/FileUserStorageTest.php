<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\FileUserStorage;
use PHPUnit\Framework\TestCase;

final class FileUserStorageTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/pinba-file-user-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    public function testLoadUsersReturnsEmptyArrayWhenFileIsMissing(): void
    {
        $storage = new FileUserStorage($this->projectDir, 'config/users.yaml');

        self::assertSame([], $storage->loadUsers());
    }

    public function testUpsertUserPersistsRecordWithDefaultRole(): void
    {
        $storage = new FileUserStorage($this->projectDir, 'config/users.yaml');
        $storage->upsertUser('admin@example.com', 'hashed-password', [], 'example.local');

        self::assertSame(
            [
                'admin@example.com' => [
                    'password' => 'hashed-password',
                    'roles' => ['ROLE_USER'],
                    'hosts' => 'example.local',
                ],
            ],
            $storage->loadUsers()
        );
    }

    public function testReplaceUsersOverwritesEntireCollection(): void
    {
        $storage = new FileUserStorage($this->projectDir, 'config/users.yaml');
        $storage->replaceUsers([
            'admin@example.com' => [
                'password' => 'hashed-password',
                'roles' => ['ROLE_ADMIN'],
            ],
        ]);

        self::assertSame(
            [
                'admin@example.com' => [
                    'password' => 'hashed-password',
                    'roles' => ['ROLE_ADMIN'],
                ],
            ],
            $storage->loadUsers()
        );
    }

    public function testMcpGenerationSurvivesUserUpdatesAndChangesAfterReplacement(): void
    {
        $storage = new FileUserStorage($this->projectDir, 'config/users.yaml');
        $storage->upsertUser('user', 'password');
        self::assertSame(1, $storage->initializeMcpGenerations());
        $original = $storage->loadUsers()['user'] ?? null;
        self::assertIsArray($original);
        $original = $original['mcp_generation'];
        self::assertSame(0, $storage->initializeMcpGenerations());
        $storage->upsertUser('user', 'new-password');
        $updated = $storage->loadUsers()['user'] ?? null;
        self::assertIsArray($updated);
        self::assertSame($original, $updated['mcp_generation']);
        $storage->replaceUsers([]);
        $storage->upsertUser('user', 'password');
        self::assertSame(1, $storage->initializeMcpGenerations());
        $replacement = $storage->loadUsers()['user'] ?? null;
        self::assertIsArray($replacement);
        self::assertNotSame($original, $replacement['mcp_generation']);
    }

    public function testDuplicateMcpGenerationsAreRejected(): void
    {
        $storage = new FileUserStorage($this->projectDir, 'config/users.yaml');
        $generation = str_repeat('a', 64);
        $storage->replaceUsers([
            'a' => ['password' => 'x', 'mcp_generation' => $generation],
            'b' => ['password' => 'x', 'mcp_generation' => $generation],
        ]);
        self::assertNull($storage->getMcpGeneration('a'));
        $this->expectException(\RuntimeException::class);
        $storage->initializeMcpGenerations();
    }

    public function testMcpInitializationPreservesCommentedUserFile(): void
    {
        $path = $this->projectDir . '/users.yaml';
        $original = "# Owner's configuration\nsecure:\n    users:\n        user:\n            password: hash\n";
        file_put_contents($path, $original);
        $storage = new FileUserStorage($this->projectDir, 'users.yaml');

        try {
            $storage->initializeMcpGenerations();
            self::fail('Expected initialization to reject a commented file.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('comments', $exception->getMessage());
        }

        self::assertSame($original, file_get_contents($path));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($directory);
    }
}
