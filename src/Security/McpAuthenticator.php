<?php

declare(strict_types=1);

namespace App\Security;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class McpAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly McpIdentityResolver $resolver,
        private readonly bool $enabled,
        private readonly Connection $connection,
        private readonly RateLimiterFactory $credentialLimiter,
        private readonly RateLimiterFactory $accountLimiter,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        if (!$this->enabled || !McpTransportSecurity::isAllowed($request)) {
            throw new BadCredentialsException();
        }
        $authorization = $request->headers->get('Authorization', '');
        $request->headers->remove('Authorization');
        if (!preg_match('/\ABearer ([a-f0-9]{32}\.[a-f0-9]{64})\z/i', $authorization, $matches)) {
            throw new BadCredentialsException();
        }
        $identity = $this->resolver->resolve($matches[1]);
        if ($identity === null) {
            throw new BadCredentialsException();
        }
        $sessionId = $request->headers->get('Mcp-Session-Id');
        if ($sessionId !== null) {
            if ($sessionId === '' || strlen($sessionId) > 255 || !preg_match('/\A[\x21-\x7e]+\z/', $sessionId)) {
                throw new BadCredentialsException();
            }
            $owner = $this->connection->fetchOne(
                'SELECT credential_id FROM mcp_session WHERE session_id = ? AND expires_at > ?',
                [$sessionId, gmdate('Y-m-d H:i:s')]
            );
            if (!is_string($owner) || !hash_equals($identity->credentialId, $owner)) {
                throw new BadCredentialsException();
            }
        }
        $contentLength = $request->headers->get('Content-Length');
        if (($contentLength !== null && ctype_digit($contentLength) && (int) $contentLength > 65536)
            || strlen($request->getContent()) > 65536) {
            throw new McpPayloadTooLargeException();
        }
        $account = hash('sha256', $identity->user::class . ':' . $identity->user->getUserIdentifier());
        if (!$this->credentialLimiter->create($identity->credentialId)->consume()->isAccepted()
            || !$this->accountLimiter->create($account)->consume()->isAccepted()) {
            throw new McpRateLimitException();
        }
        $request->attributes->set('_mcp_identity', $identity);
        $request->attributes->set('_mcp_started_at', microtime(true));

        return new SelfValidatingPassport(new UserBadge($identity->user->getUserIdentifier(), static fn () => $identity->user));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof McpPayloadTooLargeException) {
            return new Response('', Response::HTTP_REQUEST_ENTITY_TOO_LARGE, ['Cache-Control' => 'no-store']);
        }
        if ($exception instanceof McpRateLimitException) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => '60', 'Cache-Control' => 'no-store']);
        }

        return $this->unauthorized();
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->unauthorized();
    }

    private function unauthorized(): Response
    {
        return new Response('', Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer', 'Cache-Control' => 'no-store']);
    }
}
