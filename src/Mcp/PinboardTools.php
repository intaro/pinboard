<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Security\McpIdentity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PinboardTools
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RequestStack $requests,
        private readonly RequestReference $references,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return array{sites: list<array{server_name: string, hostnames: list<string>}>, hostnames_truncated: bool}
     */
    #[McpTool(name: 'pinboard_list_sites', description: 'List authorized sites and recently observed hostnames.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listSites(): array
    {
        $authorizedSites = $this->identity()->sites;
        $params = [];
        $placeholders = [];
        $hosts = [];
        foreach ($authorizedSites as $index => $site) {
            $key = 'site' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $site;
            $hosts[$site] = [];
        }
        $rows = $this->fetchAllLimited(
            'SELECT server_name, hostname FROM mcp_request WHERE server_name IN (' . implode(', ', $placeholders)
            . ') GROUP BY server_name, hostname ORDER BY server_name, hostname LIMIT 1001',
            $params
        );
        foreach (array_slice($rows, 0, 1000) as $row) {
            $serverName = $row['server_name'] ?? null;
            $hostname = $row['hostname'] ?? null;
            if (is_string($serverName) && is_string($hostname) && $hostname !== ''
                && in_array($serverName, $authorizedSites, true)) {
                $hosts[$serverName][] = $hostname;
            }
        }
        $sites = [];
        foreach ($authorizedSites as $site) {
            $sites[] = ['server_name' => $site, 'hostnames' => $hosts[$site]];
        }

        return ['sites' => $sites, 'hostnames_truncated' => count($rows) > 1000];
    }

    /**
     * List recent retained requests. Times are milliseconds and peak memory is bytes.
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'pinboard_list_live_requests', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listLiveRequests(string $serverName, ?string $hostname = null, int $seconds = 60, int $limit = 25, string $sort = 'recent', ?string $scriptPrefix = null, ?string $tagName = null, ?string $tagValue = null): array
    {
        $identity = $this->identity();
        if (!in_array($serverName, $identity->sites, true)) {
            throw new \InvalidArgumentException('Site is unavailable.');
        }
        if ($seconds < 1 || $seconds > 300 || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Invalid time window or limit.');
        }
        if (($tagName === null) !== ($tagValue === null) || ($tagName !== null && ($tagName === '' || strlen($tagName) > 64 || strlen((string) $tagValue) > 64))) {
            throw new \InvalidArgumentException('Provide both a tag name and value.');
        }
        if ($scriptPrefix !== null && strlen($scriptPrefix) > 128) {
            throw new \InvalidArgumentException('Script prefix is too long.');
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
        $rows = $this->fetchAllLimited(
            "SELECT id, server_name, hostname, script_name, req_time, ru_utime, ru_stime, mem_peak_usage, status, timestamp, tags, generation, instance, timers_cnt FROM mcp_request WHERE server_name = :server AND timestamp >= :since AND timestamp <= :until $hostCondition ORDER BY $order LIMIT 1001",
            $params
        );
        $scanTruncated = count($rows) > 1000;
        $items = [];
        foreach (array_slice($rows, 0, 1000) as $row) {
            if (($row['server_name'] ?? null) !== $serverName) {
                continue;
            }
            if ($scriptPrefix !== null && (!is_string($row['script_name']) || !str_starts_with(urldecode($row['script_name']), $scriptPrefix))) {
                continue;
            }
            if ($tagName !== null) {
                $matched = false;
                $tags = is_string($row['tags'] ?? null) ? $row['tags'] : '';
                foreach (explode(',', $tags) as $tag) {
                    $pair = explode('=', $tag, 2);
                    if (count($pair) === 2 && trim($pair[0]) === $tagName && trim($pair[1]) === $tagValue) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
            }
            $items[] = [
                'reference' => $this->references->create($row, $identity->credentialId),
                'id' => $row['id'],
                'url' => $this->urls->generate('timers_show', ['type' => 'live', 'requestId' => $row['id']], UrlGeneratorInterface::ABSOLUTE_URL),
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

        $truncated = count($items) > $limit;

        return ['requests' => array_slice($items, 0, $limit), 'truncated' => $truncated, 'scan_truncated' => $scanTruncated, 'scanned' => min(count($rows), 1000), 'window_seconds' => $seconds];
    }

    /**
     * Read timers for a live request reference. Values are returned only when
     * the collector supplies atomic request and timer ownership identities.
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'pinboard_get_request', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getRequest(string $reference): array
    {
        $identity = $this->identity();
        $ref = $this->references->verify($reference, $identity->credentialId);
        if ($ref === null || !in_array($ref['server'], $identity->sites, true) || !$this->requestStillMatches($ref)) {
            return ['error' => 'not_found_or_unavailable'];
        }
        $rows = $this->fetchAllLimited(
            'SELECT timer_id, request_id, generation, instance, server_name, hostname, timer_value, hit_count, tag_name, value, ru_utime, ru_stime, tag_count FROM mcp_timertag WHERE request_id = ? AND generation = ? AND instance = ? LIMIT 1001',
            [$ref['id'], $ref['generation'], $ref['instance']]
        );
        $truncated = count($rows) > 1000;
        $timers = [];
        $tagCounts = [];
        foreach (array_slice($rows, 0, 1000) as $row) {
            $requestId = $row['request_id'] ?? null;
            $generation = $row['generation'] ?? null;
            $timerId = $row['timer_id'] ?? null;
            if ((!is_int($requestId) && !is_string($requestId)) || (string) $requestId !== $ref['id']
                || (!is_int($generation) && !is_string($generation)) || (string) $generation !== $ref['generation']
                || ($row['instance'] ?? null) !== $ref['instance']
                || ($row['server_name'] ?? null) !== $ref['server']
                || ($row['hostname'] ?? null) !== $ref['hostname']
                || (!is_int($timerId) && !is_string($timerId)) || !ctype_digit((string) $timerId)) {
                continue;
            }
            $key = (string) $timerId;
            if (!is_numeric($row['tag_count'] ?? null) || (int) $row['tag_count'] < 1) {
                continue;
            }
            if (!isset($tagCounts[$key])) {
                $tagCounts[$key] = ['expected' => (int) $row['tag_count'], 'seen' => 0];
            }
            if ($tagCounts[$key]['expected'] !== (int) $row['tag_count']) {
                return ['error' => 'not_found_or_unavailable'];
            }
            ++$tagCounts[$key]['seen'];
            if (!isset($timers[$key])) {
                $timers[$key] = [
                    'id' => $key,
                    'elapsed_ms' => is_numeric($row['timer_value'] ?? null) ? (float) $row['timer_value'] * 1000 : null,
                    'cpu_user_ms' => is_numeric($row['ru_utime'] ?? null) ? (float) $row['ru_utime'] * 1000 : null,
                    'cpu_system_ms' => is_numeric($row['ru_stime'] ?? null) ? (float) $row['ru_stime'] * 1000 : null,
                    'hit_count' => is_numeric($row['hit_count'] ?? null) ? (int) $row['hit_count'] : null,
                    'tags' => [],
                ];
            }
            $tagName = $row['tag_name'] ?? null;
            $tagValue = $row['value'] ?? null;
            if (is_string($tagName) && is_string($tagValue) && !in_array($tagName, ['__server_name', '__hostname'], true)) {
                $timers[$key]['tags'][$tagName] = $tagValue;
            }
        }
        if (!$this->requestStillMatches($ref)) {
            return ['error' => 'not_found_or_unavailable'];
        }
        while ($timers !== [] && strlen(json_encode($timers, JSON_THROW_ON_ERROR)) > 60000) {
            array_pop($timers);
            $truncated = true;
        }

        $complete = !$truncated && count($timers) === (int) $ref['timer_count'];
        foreach ($tagCounts as $counts) {
            if ($counts['seen'] !== $counts['expected']) {
                $complete = false;
            }
        }

        return ['server_name' => $ref['server'], 'hostname' => $ref['hostname'], 'timers' => array_values($timers), 'truncated' => $truncated, 'timers_complete' => $complete];
    }

    /**
     * @param array{id: string, generation: string, instance: string, server: string, hostname: string, timer_count: string} $ref
     * @phpstan-impure
     */
    private function requestStillMatches(array $ref): bool
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, generation, instance, server_name, hostname FROM mcp_request WHERE id = ?',
            [$ref['id']]
        );
        if ($row === false) {
            return false;
        }
        $id = $row['id'] ?? null;
        $generation = $row['generation'] ?? null;

        return (is_int($id) || is_string($id)) && (string) $id === $ref['id']
            && (is_int($generation) || is_string($generation)) && (string) $generation === $ref['generation']
            && ($row['instance'] ?? null) === $ref['instance']
            && ($row['server_name'] ?? null) === $ref['server']
            && ($row['hostname'] ?? null) === $ref['hostname'];
    }

    /**
     * Read a saved slow request from its Pinboard detail URL.
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'pinboard_get_request_by_url', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getRequestByUrl(string $url): array
    {
        $request = $this->requests->getCurrentRequest();
        $parts = parse_url($url);
        if ($request === null || !is_array($parts) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)
            || strtolower($parts['scheme']) !== $request->getScheme()
            || strtolower($parts['host']) !== strtolower($request->getHost())
            || ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)) !== $request->getPort()
            || !is_string($parts['path'] ?? null)) {
            return ['error' => 'not_found_or_unavailable'];
        }
        $prefix = $request->getBasePath() . '/timers/req_time/';
        $path = rawurldecode($parts['path']);
        if (!str_starts_with($path, $prefix)) {
            return ['error' => 'not_found_or_unavailable'];
        }
        $identifier = substr($path, strlen($prefix));
        if (!preg_match('/\A([0-9]{1,10})::([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})\z/', $identifier, $matches)) {
            return ['error' => 'not_found_or_unavailable'];
        }
        $rows = $this->fetchAllLimited(
            'SELECT server_name FROM ipm_req_time_details WHERE request_id = ? AND created_at = ? LIMIT 2',
            [$matches[1], $matches[2]]
        );
        if (count($rows) !== 1 || !is_string($rows[0]['server_name'] ?? null)
            || !in_array($rows[0]['server_name'], $this->identity()->sites, true)) {
            return ['error' => 'not_found_or_unavailable'];
        }

        return $this->getSavedRequest($rows[0]['server_name'], (int) $matches[1], $matches[2]);
    }

    /**
     * Read a saved slow request using its server, request ID and exact UTC timestamp.
     * Legacy snapshots may lack an atomic timer association.
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'pinboard_get_saved_request', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getSavedRequest(string $serverName, int $requestId, string $createdAt): array
    {
        if (!in_array($serverName, $this->identity()->sites, true)) {
            return ['error' => 'not_found_or_unavailable'];
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $createdAt || $requestId < 0) {
            return ['error' => 'not_found_or_unavailable'];
        }
        $rows = $this->fetchAllLimited(
            'SELECT id, request_id, server_name, hostname, script_name, req_time, mem_peak_usage, tags, tags_cnt, timers_cnt, created_at, snapshot_generation, snapshot_instance FROM ipm_req_time_details WHERE request_id = ? AND created_at = ? LIMIT 2',
            [$requestId, $createdAt]
        );
        if (count($rows) !== 1 || ($rows[0]['server_name'] ?? null) !== $serverName) {
            return ['error' => 'not_found_or_unavailable'];
        }
        $row = $rows[0];
        $timers = [];
        $tagCounts = [];
        $snapshotId = $row['id'] ?? null;
        $hasSnapshot = is_string($row['snapshot_instance'] ?? null) && $row['snapshot_instance'] !== ''
            && (is_int($snapshotId) || is_string($snapshotId));
        $truncated = false;
        if ($hasSnapshot) {
            $timerRows = $this->fetchAllLimited(
                'SELECT timer_id, hit_count, value, tag_name, tag_value, snapshot_tag_count, snapshot_ru_utime, snapshot_ru_stime FROM ipm_timer WHERE snapshot_id = ? LIMIT 1001',
                [$snapshotId]
            );
            $truncated = count($timerRows) > 1000;
            foreach (array_slice($timerRows, 0, 1000) as $timerRow) {
                $timerId = $timerRow['timer_id'] ?? null;
                if ((!is_int($timerId) && !is_string($timerId)) || !ctype_digit((string) $timerId)) {
                    continue;
                }
                $key = (string) $timerId;
                if (!is_numeric($timerRow['snapshot_tag_count'] ?? null) || (int) $timerRow['snapshot_tag_count'] < 1) {
                    continue;
                }
                if (!isset($tagCounts[$key])) {
                    $tagCounts[$key] = ['expected' => (int) $timerRow['snapshot_tag_count'], 'seen' => 0];
                }
                if ($tagCounts[$key]['expected'] !== (int) $timerRow['snapshot_tag_count']) {
                    return ['error' => 'not_found_or_unavailable'];
                }
                ++$tagCounts[$key]['seen'];
                if (!isset($timers[$key])) {
                    $timers[$key] = [
                        'id' => $key,
                        'elapsed_ms' => is_numeric($timerRow['value'] ?? null) ? (float) $timerRow['value'] * 1000 : null,
                        'cpu_user_ms' => is_numeric($timerRow['snapshot_ru_utime'] ?? null) ? (float) $timerRow['snapshot_ru_utime'] * 1000 : null,
                        'cpu_system_ms' => is_numeric($timerRow['snapshot_ru_stime'] ?? null) ? (float) $timerRow['snapshot_ru_stime'] * 1000 : null,
                        'hit_count' => is_numeric($timerRow['hit_count'] ?? null) ? (int) $timerRow['hit_count'] : null,
                        'tags' => [],
                    ];
                }
                $tagName = $timerRow['tag_name'] ?? null;
                $tagValue = $timerRow['tag_value'] ?? null;
                if (is_string($tagName) && is_string($tagValue) && !in_array($tagName, ['__server_name', '__hostname'], true)) {
                    $timers[$key]['tags'][$tagName] = $tagValue;
                }
            }
        }
        while ($timers !== [] && strlen(json_encode($timers, JSON_THROW_ON_ERROR)) > 60000) {
            array_pop($timers);
            $truncated = true;
        }
        $expectedTimers = $row['timers_cnt'] ?? null;
        $complete = $hasSnapshot && !$truncated && is_numeric($expectedTimers) && count($timers) === (int) $expectedTimers;
        foreach ($tagCounts as $counts) {
            if ($counts['seen'] !== $counts['expected']) {
                $complete = false;
            }
        }

        return [
            'server_name' => $row['server_name'],
            'hostname' => $row['hostname'],
            'url' => $this->urls->generate('timers_show', ['type' => 'req_time', 'requestId' => $requestId . '::' . $createdAt], UrlGeneratorInterface::ABSOLUTE_URL),
            'script_name' => $row['script_name'],
            'elapsed_ms' => is_numeric($row['req_time']) ? (float) $row['req_time'] * 1000 : null,
            'peak_memory_bytes' => is_numeric($row['mem_peak_usage']) ? (float) $row['mem_peak_usage'] : null,
            'created_at' => $date->format(DATE_ATOM),
            'timers_available' => $hasSnapshot,
            'timers_complete' => $complete,
            'timers' => array_values($timers),
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<int<0, max>|string, int|string> $params
     * @return list<array<string, mixed>>
     */
    private function fetchAllLimited(string $sql, array $params): array
    {
        if ($this->connection->getDatabasePlatform() instanceof MariaDBPlatform) {
            $sql = 'SET STATEMENT max_statement_time=2 FOR ' . $sql;
        } else {
            $sql = 'SELECT /*+ MAX_EXECUTION_TIME(2000) */ ' . substr($sql, 7);
        }

        return $this->connection->fetchAllAssociative($sql, $params);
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
