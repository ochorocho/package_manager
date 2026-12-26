<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Command;

use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Attribute\AsNonSchedulableCommand;

#[AsNonSchedulableCommand]
#[AsCommand(
    name: BackgroundOperationService::COMMAND,
    description: 'Runs the package operation that was started in the Package Manager module',
    hidden: true,
)]
final class RunOperationCommand extends Command
{
    public function __construct(
        private readonly BackgroundOperationService $operationService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'ID of the operation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->operationService->run((string)$input->getArgument('id'))) {
            $output->writeln('There is no such operation waiting to be started.');
            return Command::FAILURE;
        }
        return Command::SUCCESS;
    }
}
