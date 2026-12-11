<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Profiler\Profiler;

#[AsEventListener(event: KernelEvents::REQUEST, priority: 24)]
final class McpProfilerListener
{
    public function __construct(private readonly ?Profiler $profiler = null)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (in_array($event->getRequest()->attributes->get('_route'), ['_mcp_endpoint_pinboard', 'mcp_credentials'], true)) {
            $this->profiler?->disable();
        }
    }
}
