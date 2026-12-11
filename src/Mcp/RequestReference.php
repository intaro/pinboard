<?php

declare(strict_types=1);

namespace App\Mcp;

final class RequestReference
{
    public function __construct(private readonly string $secret)
    {
    }

    /** @param array<string, mixed> $row */
    public function create(array $row, string $credentialId): ?string
    {
        $id = $row['id'] ?? null;
        $generation = $row['generation'] ?? null;
        $instance = $row['instance'] ?? null;
        $server = $row['server_name'] ?? null;
        $hostname = $row['hostname'] ?? null;
        $timerCount = $row['timers_cnt'] ?? null;
        if ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id)
            || (!is_int($generation) && !is_string($generation)) || !ctype_digit((string) $generation)
            || !is_string($instance) || !preg_match('/\A[a-f0-9]{32}\z/', $instance)
            || !is_string($server) || $server === '' || !is_string($hostname)
            || (!is_int($timerCount) && !is_string($timerCount)) || !ctype_digit((string) $timerCount)
            || strlen($this->secret) < 32) {
            return null;
        }
        $data = json_encode([
            'id' => (string) $id,
            'generation' => (string) $generation,
            'instance' => $instance,
            'server' => $server,
            'hostname' => $hostname,
            'timer_count' => (string) $timerCount,
            'credential' => $credentialId,
            'expires' => time() + 300,
        ], JSON_THROW_ON_ERROR);
        $body = rtrim(strtr(base64_encode($data), '+/', '-_'), '=');

        return $body . '.' . hash_hmac('sha256', 'pinboard-request:' . $body, $this->secret);
    }

    /** @return array{id: string, generation: string, instance: string, server: string, hostname: string, timer_count: string}|null */
    public function verify(string $reference, string $credentialId): ?array
    {
        if (strlen($this->secret) < 32 || strlen($reference) > 2048 || !preg_match('/\A([A-Za-z0-9_-]+)\.([a-f0-9]{64})\z/', $reference, $parts)) {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', 'pinboard-request:' . $parts[1], $this->secret), $parts[2])) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data) || !is_string($data['id'] ?? null) || !ctype_digit($data['id'])
            || !is_string($data['generation'] ?? null) || !ctype_digit($data['generation'])
            || !is_string($data['instance'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $data['instance'])
            || !is_string($data['server'] ?? null) || $data['server'] === ''
            || !is_string($data['hostname'] ?? null)
            || !is_string($data['timer_count'] ?? null) || !ctype_digit($data['timer_count'])
            || ($data['credential'] ?? null) !== $credentialId
            || !is_int($data['expires'] ?? null) || $data['expires'] < time()) {
            return null;
        }

        return [
            'id' => $data['id'],
            'generation' => $data['generation'],
            'instance' => $data['instance'],
            'server' => $data['server'],
            'hostname' => $data['hostname'],
            'timer_count' => $data['timer_count'],
        ];
    }
}
