<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs\Console;

use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fails with an exception the console application turns into exit code `1`.
 */
final class FailingCommandStub extends Command
{
    public function __construct()
    {
        parent::__construct('app:fail');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        throw new RuntimeException(
            'Import failed.',
        );
    }
}
