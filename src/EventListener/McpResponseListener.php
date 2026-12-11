<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Security\McpIdentity;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::RESPONSE)]
final class McpResponseListener
{
    public function __construct(private readonly Connection $connection, private readonly LoggerInterface $logger)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if ($event->getRequest()->attributes->get('_route') === '_mcp_endpoint_pinboard') {
            $event->getResponse()->headers->set('Cache-Control', 'no-store, private');
            $identity = $event->getRequest()->attributes->get('_mcp_identity');
            if ($identity instanceof McpIdentity) {
                $request = $event->getRequest();
                $payload = json_decode($request->getContent(), true);
                $method = is_array($payload) && is_string($payload['method'] ?? null) ? $payload['method'] : '';
                $params = is_array($payload) && is_array($payload['params'] ?? null) ? $payload['params'] : [];
                $tool = is_string($params['name'] ?? null) ? $params['name'] : '';
                $allowedMethods = ['initialize', 'tools/list', 'tools/call', 'notifications/initialized'];
                $allowedTools = ['pinboard_list_sites', 'pinboard_list_live_requests', 'pinboard_get_request', 'pinboard_get_saved_request', 'pinboard_get_request_by_url'];
                $started = $request->attributes->get('_mcp_started_at');
                $this->logger->info('MCP request', [
                    'credential_id' => $identity->credentialId,
                    'account' => hash('sha256', $identity->user::class . ':' . $identity->user->getUserIdentifier()),
                    'method' => in_array($method, $allowedMethods, true) ? $method : 'other',
                    'tool' => in_array($tool, $allowedTools, true) ? $tool : null,
                    'http_status' => $event->getResponse()->getStatusCode(),
                    'duration_ms' => is_float($started) ? (int) ((microtime(true) - $started) * 1000) : null,
                ]);
            }
            $sessionId = $event->getResponse()->headers->get('Mcp-Session-Id');
            if ($identity instanceof McpIdentity && is_string($sessionId) && $sessionId !== '' && $event->getRequest()->headers->get('Mcp-Session-Id') === null) {
                $this->connection->executeStatement('DELETE FROM mcp_session WHERE expires_at < ?', [gmdate('Y-m-d H:i:s')]);
                $this->connection->executeStatement(
                    'INSERT INTO mcp_session (session_id, credential_id, expires_at) VALUES (?, ?, ?)',
                    [$sessionId, $identity->credentialId, gmdate('Y-m-d H:i:s', time() + 3600)]
                );
            }
        }
    }
}
