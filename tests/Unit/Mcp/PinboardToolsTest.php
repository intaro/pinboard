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

final class PinboardToolsTest extends TestCase
{
    public function testSiteListingFiltersHostnamesAgainstCredentialScope(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('fetchAllAssociative')->willReturn([
            ['server_name' => 'site-a', 'hostname' => 'web-1'],
            ['server_name' => 'site-b', 'hostname' => 'private-host'],
        ]);
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $tools = new PinboardTools($connection, $stack, new RequestReference(str_repeat('s', 32)), $this->createStub(UrlGeneratorInterface::class));

        self::assertSame([
            'sites' => [['server_name' => 'site-a', 'hostnames' => ['web-1']]],
            'hostnames_truncated' => false,
        ], $tools->listSites());
    }

    public function testRowsOutsideExactSiteAreNotReturned(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'server_name' => 'site-b', 'hostname' => 'host', 'script_name' => '/', 'req_time' => 1, 'ru_utime' => 1, 'ru_stime' => 0, 'mem_peak_usage' => 42, 'status' => 200, 'timestamp' => 1, 'tags' => 'bench_run=baseline-01'],
            ['id' => 2, 'server_name' => 'site-a', 'hostname' => 'host', 'script_name' => '/', 'req_time' => 0.5, 'ru_utime' => 0.1, 'ru_stime' => 0.2, 'mem_peak_usage' => 64, 'status' => 200, 'timestamp' => 1, 'tags' => 'bench_run=baseline-01'],
        ]);
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $result = (new PinboardTools($connection, $stack, new RequestReference(str_repeat('s', 32)), $this->createStub(UrlGeneratorInterface::class)))->listLiveRequests('site-a');

        $requests = $result['requests'];
        self::assertIsArray($requests);
        self::assertCount(1, $requests);
        self::assertIsArray($requests[0]);
        self::assertSame(500.0, $requests[0]['elapsed_ms']);
        $filtered = (new PinboardTools($connection, $stack, new RequestReference(str_repeat('s', 32)), $this->createStub(UrlGeneratorInterface::class)))->listLiveRequests('site-a', tagName: 'bench_run', tagValue: 'baseline-01');
        self::assertIsArray($filtered['requests']);
        self::assertCount(1, $filtered['requests']);
        $filtered = (new PinboardTools($connection, $stack, new RequestReference(str_repeat('s', 32)), $this->createStub(UrlGeneratorInterface::class)))->listLiveRequests('site-a', tagName: 'bench_run', tagValue: 'baseline');
        self::assertSame([], $filtered['requests']);
    }

    public function testSavedRequestUrlMustMatchPinboardOrigin(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchAllAssociative');
        $request = Request::create('https://pinboard.example.com/mcp');
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $tools = new PinboardTools($connection, $stack, new RequestReference(str_repeat('s', 32)), $this->createStub(UrlGeneratorInterface::class));

        self::assertSame(
            ['error' => 'not_found_or_unavailable'],
            $tools->getRequestByUrl('https://other.example.com/timers/req_time/1::2026-12-04%2016:41:55')
        );
    }

    public function testAmbiguousSavedRequestIsUnavailable(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('fetchAllAssociative')->willReturn([
            ['server_name' => 'site-a'],
            ['server_name' => 'site-b'],
        ]);
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $tools = new PinboardTools($connection, $stack, new RequestReference(str_repeat('s', 32)), $this->createStub(UrlGeneratorInterface::class));

        self::assertSame(['error' => 'not_found_or_unavailable'], $tools->getSavedRequest('site-a', 1, '2026-12-04 16:41:55'));
        self::assertSame(['error' => 'not_found_or_unavailable'], $tools->getSavedRequest('site-b', 1, '2026-12-04 16:41:55'));
    }

    public function testCredentialCannotQueryAnotherSite(): void
    {
        $request = new Request();
        $request->attributes->set('_mcp_identity', new McpIdentity(new FileUser('user', 'password'), 'credential', ['site-a']));
        $stack = new RequestStack();
        $stack->push($request);
        $tools = new PinboardTools($this->createStub(Connection::class), $stack, new RequestReference(str_repeat('s', 32)), $this->createStub(UrlGeneratorInterface::class));

        $this->expectException(\InvalidArgumentException::class);
        $tools->listLiveRequests('site-b');
    }
}
