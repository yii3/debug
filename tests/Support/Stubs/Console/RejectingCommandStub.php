<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs\Console;

use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fails with an exception whose message carries a sensitive assignment and free text.
 */
final class RejectingCommandStub extends Command
{
    /**
     * Message of the exception the command throws.
     */
    public const string MESSAGE = 'Rejected password=hunter2 note free-text-marker';

    public function __construct()
    {
        parent::__construct('app:reject');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        throw new RuntimeException(
            self::MESSAGE,
        );
    }
}
