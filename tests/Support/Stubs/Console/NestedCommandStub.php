<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{ArrayInput, InputInterface};
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Runs a failing command and an unknown command through the application, handling both failures itself.
 */
final class NestedCommandStub extends Command
{
    public function __construct()
    {
        parent::__construct('app:outer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach (['app:fail', 'zzz:missing'] as $name) {
            $nested = new ArrayInput(['command' => $name]);

            $nested->setInteractive(false);

            try {
                $this->getApplication()?->doRun($nested, $output);
            } catch (Throwable) {
                // The outer command recovers from the failure of the nested one.
            }
        }

        return self::SUCCESS;
    }
}
