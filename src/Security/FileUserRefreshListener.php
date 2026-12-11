<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

final class FileUserRefreshListener
{
    public function __invoke(CheckRefreshedUserEvent $event): void
    {
        $original = $event->getOriginalUser();
        $refreshed = $event->getRefreshedUser();
        if ($original instanceof FileUser && $refreshed instanceof FileUser
            && $original->getMcpGeneration() !== $refreshed->getMcpGeneration()) {
            $event->setUserChanged(true);
        }
    }
}
