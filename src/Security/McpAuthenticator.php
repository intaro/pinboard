<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
    public function __construct(private readonly McpIdentityResolver $resolver)
    {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $authorization = $request->headers->get('Authorization', '');
        if (!preg_match('/\ABearer ([a-f0-9]{32}\.[a-f0-9]{64})\z/i', $authorization, $matches)) {
            throw new BadCredentialsException();
        }
        $identity = $this->resolver->resolve($matches[1]);
        if ($identity === null) {
            throw new BadCredentialsException();
        }
        $request->attributes->set('_mcp_identity', $identity);

        return new SelfValidatingPassport(new UserBadge($identity->user->getUserIdentifier(), static fn () => $identity->user));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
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
