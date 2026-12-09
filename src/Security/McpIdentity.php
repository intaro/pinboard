<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

final readonly class McpIdentity
{
    /** @param non-empty-list<non-empty-string> $sites */
    public function __construct(
        public UserInterface $user,
        public string $credentialId,
        public array $sites,
    ) {
    }
}
