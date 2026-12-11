<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;

final class McpTransportSecurity
{
    public static function isAllowed(Request $request): bool
    {
        if ($request->isSecure()) {
            return true;
        }

        return in_array($request->getHost(), ['localhost', '127.0.0.1', '::1'], true)
            && in_array($request->getClientIp(), ['127.0.0.1', '::1'], true);
    }
}
