<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Ends with exit code `3` without throwing.
 */
final class ExitCodeCommandStub extends Command
{
    public function __construct()
    {
        parent::__construct('app:exit');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return 3;
    }
}
