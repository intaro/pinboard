<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mcp;

use App\Mcp\PinboardTools;
use App\Mcp\RequestReference;
use App\Security\FileUser;
use App\Security\McpIdentity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class RequestReferenceTest extends TestCase
{
    public function testReferenceIsBoundToCredentialAndDetectsTampering(): void
    {
        $references = new RequestReference(str_repeat('s', 32));
        $reference = $references->create([
            'id' => 7, 'generation' => 9, 'instance' => str_repeat('a', 32),
            'server_name' => 'site-a', 'hostname' => 'host-a', 'timers_cnt' => 1,
        ], 'credential-a');
        self::assertNotNull($reference);
        self::assertNotNull($references->verify($reference, 'credential-a'));
        self::assertNull($references->verify($reference, 'credential-b'));
        self::assertNull($references->verify($reference . '0', 'credential-a'));
    }

    public function testExpiredRequestCannotReturnTimerData(): void
    {
        $row = [
            'id' => 7, 'generation' => 9, 'instance' => str_repeat('a', 32),
            'server_name' => 'site-a', 'hostname' => 'host-a', 'timers_cnt' => 1,
        ];
        $references = new RequestReference(str_repeat('s', 32));
        $reference = $references->create($row, 'credential');
        self::assertNotNull($reference);
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('fetchAssociative')->willReturnOnConsecutiveCalls($row, false);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $tools = new PinboardTools($connection, $stack, $references, $this->createStub(UrlGeneratorInterface::class));

        self::assertSame(['error' => 'not_found_or_unavailable'], $tools->getRequest($reference));
    }
    public function testTimerRowsFromAnotherSiteAreNeverReturned(): void
    {
        $row = [
            'id' => 7, 'generation' => 9, 'instance' => str_repeat('a', 32),
            'server_name' => 'site-a', 'hostname' => 'host-a', 'timers_cnt' => 1,
        ];
        $references = new RequestReference(str_repeat('s', 32));
        $reference = $references->create($row, 'credential');
        self::assertNotNull($reference);
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('fetchAssociative')->willReturn($row);
        $connection->method('fetchAllAssociative')->willReturn([
            [
                'timer_id' => 5, 'request_id' => 7, 'generation' => 9,
                'instance' => str_repeat('a', 32), 'server_name' => 'site-b', 'hostname' => 'host-a',
                'tag_name' => 'private', 'value' => 'private-value', 'tag_count' => 1,
            ],
        ]);
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $tools = new PinboardTools($connection, $stack, $references, $this->createStub(UrlGeneratorInterface::class));

        $result = $tools->getRequest($reference);
        self::assertSame([], $result['timers']);
        self::assertFalse($result['timers_complete']);
    }
}
