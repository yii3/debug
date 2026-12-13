<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs\Console;

use Closure;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs a callback under the given command name and succeeds.
 */
final class CallbackCommandStub extends Command
{
    /**
     * @param string $name Name the command is registered under.
     * @param Closure(): void $work Work the command performs.
     */
    public function __construct(string $name, private readonly Closure $work)
    {
        parent::__construct($name);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ($this->work)();

        return self::SUCCESS;
    }
}
