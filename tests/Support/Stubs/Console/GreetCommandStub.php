<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Declares an optional and an array argument, and secret, array, negatable, optional-value, and defaulted options.
 */
final class GreetCommandStub extends Command
{
    public function __construct()
    {
        parent::__construct('app:greet');
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::OPTIONAL, 'Name to greet.', 'World')
            ->addArgument('extra', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Extra words.')
            ->addOption('secret', 's|p', InputOption::VALUE_REQUIRED, 'Secret the command uses.')
            ->addOption('tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tags to apply.')
            ->addOption('color', null, InputOption::VALUE_NONE | InputOption::VALUE_NEGATABLE, 'Whether to colorize.')
            ->addOption('format', null, InputOption::VALUE_OPTIONAL, 'Output format.')
            ->addOption('times', 't', InputOption::VALUE_REQUIRED, 'Repetitions.', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Hello');

        return self::SUCCESS;
    }
}
