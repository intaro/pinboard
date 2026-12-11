<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\McpAuthorizationEpoch;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'mcp:revoke-all', description: 'Invalidate all previously issued MCP credentials')]
final class RotateMcpEpochCommand extends Command
{
    public function __construct(private readonly McpAuthorizationEpoch $epoch)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->epoch->rotateIfInitialized();
        $output->writeln('Existing MCP credentials have been invalidated.');

        return Command::SUCCESS;
    }
}
