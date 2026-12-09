<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mcp;

use App\Mcp\PinboardTools;
use App\Security\FileUser;
use App\Security\McpIdentity;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class PinboardToolsTest extends TestCase
{
    public function testRowsOutsideExactSiteAreNotReturned(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'server_name' => 'site-b', 'hostname' => 'host', 'script_name' => '/', 'req_time' => 1, 'ru_utime' => 1, 'ru_stime' => 0, 'mem_peak_usage' => 42, 'status' => 200, 'timestamp' => 1],
            ['id' => 2, 'server_name' => 'site-a', 'hostname' => 'host', 'script_name' => '/', 'req_time' => 0.5, 'ru_utime' => 0.1, 'ru_stime' => 0.2, 'mem_peak_usage' => 64, 'status' => 200, 'timestamp' => 1],
        ]);
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $result = (new PinboardTools($connection, $stack))->listLiveRequests('site-a');

        $requests = $result['requests'];
        self::assertIsArray($requests);
        self::assertCount(1, $requests);
        self::assertIsArray($requests[0]);
        self::assertSame(500.0, $requests[0]['elapsed_ms']);
    }

    public function testCredentialCannotQueryAnotherSite(): void
    {
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $tools = new PinboardTools($this->createStub(Connection::class), $stack);

        $this->expectException(\InvalidArgumentException::class);
        $tools->listLiveRequests('site-b');
    }
}
