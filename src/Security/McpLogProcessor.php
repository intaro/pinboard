<?php

declare(strict_types=1);

namespace App\Security;

use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\RequestStack;

final class McpLogProcessor
{
    public function __construct(private readonly RequestStack $requests)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $route = $this->requests->getCurrentRequest()?->attributes->get('_route');
        if ($record->channel === 'mcp' || in_array($route, ['_mcp_endpoint_pinboard', 'mcp_credentials'], true)) {
            return $record->with(message: 'MCP event', context: [], extra: []);
        }

        return $record;
    }
}
