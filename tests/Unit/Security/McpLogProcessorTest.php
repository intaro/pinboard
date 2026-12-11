<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\McpLogProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class McpLogProcessorTest extends TestCase
{
    public function testMcpAndItsDatabaseEventsDropPayloads(): void
    {
        $stack = new RequestStack();
        $request = new Request();
        $request->attributes->set('_route', '_mcp_endpoint_pinboard');
        $stack->push($request);
        $record = new LogRecord(new \DateTimeImmutable(), 'doctrine', Level::Debug, 'query containing private data', ['params' => ['private-data']]);
        $processed = (new McpLogProcessor($stack))($record);

        self::assertSame('MCP event', $processed->message);
        self::assertSame([], $processed->context);
    }
}
