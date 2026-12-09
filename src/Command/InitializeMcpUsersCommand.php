<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\FileUserStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'mcp:initialize-file-users', description: 'Initialize MCP identities for file users')]
final class InitializeMcpUsersCommand extends Command
{
    public function __construct(private readonly FileUserStorage $storage)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->storage->initializeMcpGenerations();
        $output->writeln(sprintf('Initialized %d file user identities.', $count));

        return Command::SUCCESS;
    }
}
