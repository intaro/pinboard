<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Security\McpIdentity;
use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\HttpFoundation\RequestStack;

final class PinboardTools
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RequestStack $requests,
    ) {
    }

    /** @return array{sites: list<string>} */
    #[McpTool(name: 'pinboard_list_sites', description: 'List sites available to this credential.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listSites(): array
    {
        return ['sites' => $this->identity()->sites];
    }

    /**
     * List recent retained requests. Times are milliseconds and peak memory is bytes.
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'pinboard_list_live_requests', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listLiveRequests(string $serverName, ?string $hostname = null, int $seconds = 60, int $limit = 25, string $sort = 'recent'): array
    {
        $identity = $this->identity();
        if (!in_array($serverName, $identity->sites, true)) {
            throw new \InvalidArgumentException('Site is unavailable.');
        }
        if ($seconds < 1 || $seconds > 300 || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Invalid time window or limit.');
        }
        $order = match ($sort) {
            'recent' => 'timestamp DESC, id DESC',
            'elapsed' => 'req_time DESC, timestamp DESC, id DESC',
            'cpu' => '(ru_utime + ru_stime) DESC, timestamp DESC, id DESC',
            'peak_memory' => 'mem_peak_usage DESC, timestamp DESC, id DESC',
            default => throw new \InvalidArgumentException('Unknown sort order.'),
        };
        $params = ['server' => $serverName, 'since' => time() - $seconds, 'until' => time()];
        $hostCondition = '';
        if ($hostname !== null && $hostname !== '') {
            $hostCondition = ' AND hostname = :hostname';
            $params['hostname'] = $hostname;
        }
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, server_name, hostname, script_name, req_time, ru_utime, ru_stime, mem_peak_usage, status, timestamp FROM request WHERE server_name = :server AND timestamp >= :since AND timestamp <= :until $hostCondition ORDER BY $order LIMIT " . ($limit + 1),
            $params
        );
        $truncated = count($rows) > $limit;
        $items = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (($row['server_name'] ?? null) !== $serverName) {
                continue;
            }
            $items[] = [
                'id' => $row['id'],
                'server_name' => $row['server_name'],
                'hostname' => $row['hostname'],
                'script_name' => $row['script_name'],
                'elapsed_ms' => is_numeric($row['req_time']) ? (float) $row['req_time'] * 1000 : null,
                'cpu_user_ms' => is_numeric($row['ru_utime']) ? (float) $row['ru_utime'] * 1000 : null,
                'cpu_system_ms' => is_numeric($row['ru_stime']) ? (float) $row['ru_stime'] * 1000 : null,
                'peak_memory_bytes' => is_numeric($row['mem_peak_usage']) ? (float) $row['mem_peak_usage'] : null,
                'status' => $row['status'],
                'timestamp' => is_numeric($row['timestamp']) ? gmdate(DATE_ATOM, (int) $row['timestamp']) : null,
            ];
        }

        return ['requests' => $items, 'truncated' => $truncated, 'window_seconds' => $seconds];
    }

    private function identity(): McpIdentity
    {
        $identity = $this->requests->getCurrentRequest()?->attributes->get('_mcp_identity');
        if (!$identity instanceof McpIdentity) {
            throw new \LogicException('MCP identity is unavailable.');
        }

        return $identity;
    }
}
