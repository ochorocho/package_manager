<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Attribute\AsNonSchedulableCommand;

/**
 * Runs "upgrade:run" of the core, and answers its question like the user did in the module
 */
#[AsNonSchedulableCommand]
#[AsCommand(
    name: self::NAME,
    description: 'Runs an upgrade wizard that was started in the Package Manager module',
    hidden: true,
)]
final class RunWizardCommand extends Command
{
    public const NAME = 'package-manager:run-wizard';

    protected function configure(): void
    {
        $this->addArgument('identifier', InputArgument::REQUIRED, 'Identifier of the upgrade wizard')
            ->addOption('deny', null, InputOption::VALUE_NONE, 'Answer the question of the wizard with "no"');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $command = $this->getApplication()?->find('upgrade:run');
        if ($command === null) {
            return Command::FAILURE;
        }
        $answer = fopen('php://memory', 'r+');
        if ($answer === false) {
            return Command::FAILURE;
        }
        fwrite($answer, $input->getOption('deny') === true ? "no\n" : "yes\n");
        rewind($answer);

        $wizardInput = new ArrayInput(['wizardName' => (string)$input->getArgument('identifier')]);
        $wizardInput->setStream($answer);
        $wizardInput->setInteractive(true);

        return $command->run($wizardInput, $output);
    }
}
