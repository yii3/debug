<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Collector;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Panel\Console\ConsoleSnapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii3\Debug\Collector\ConsoleCollector;
use Yii3\Debug\Console\CommandInvocation;

/**
 * Unit tests for {@see ConsoleCollector} recording the command, its exception, and its exit code while started.
 */
#[Group('collector')]
#[Group('console')]
final class ConsoleCollectorTest extends TestCase
{
    public function testCaptureEncodesTheRecordedCommand(): void
    {
        $collector = new ConsoleCollector();

        $collector->startup();
        $collector->collectCommand(self::invocation());
        $collector->collectError(new RuntimeException('Import failed.'));
        $collector->collectExitCode(3);

        $snapshot = ConsoleSnapshot::fromArray($collector->capture());

        self::assertSame(
            'app:import',
            $snapshot->command,
            'Command name must be stored.',
        );
        self::assertSame(
            'yii app:import --token=[redacted]',
            $snapshot->commandLine,
            'Redacted command line must be stored.',
        );
        self::assertSame(
            'App\\Command\\ImportCommand',
            $snapshot->handler,
            'Handler must be stored.',
        );
        self::assertSame(
            ['file' => 'users.csv'],
            $snapshot->arguments(),
            'Arguments must be stored.',
        );
        self::assertSame(
            ['token' => '[redacted]'],
            $snapshot->options(),
            'Options must be stored.',
        );
        self::assertSame(
            3,
            $snapshot->exitCode,
            'Exit code must be stored.',
        );
        self::assertSame(
            'Import failed.',
            $snapshot->exception?->getMessage(),
            'Exception must be stored.',
        );
        self::assertSame(
            '/app',
            $snapshot->workingDirectory,
            'Working directory must be stored.',
        );
    }

    public function testCaptureIsNullBeforeAnyCommandWasRecorded(): void
    {
        $collector = new ConsoleCollector();

        $collector->startup();

        self::assertNull(
            $collector->capture(),
            'A started collector without a command has nothing to capture.',
        );
    }

    public function testCaptureIsNullWhileStopped(): void
    {
        $collector = new ConsoleCollector();

        $collector->collectCommand(self::invocation());

        self::assertNull(
            $collector->capture(),
            'A stopped collector must ignore the command.',
        );
    }

    public function testCaptureRedactsExceptionMessagesWithThePolicy(): void
    {
        $collector = new ConsoleCollector(new CapturePolicy(['pin']));

        $collector->startup();
        $collector->collectCommand(self::invocation());
        $collector->collectError(new RuntimeException('Import failed: pin=1234', 0, new RuntimeException('pin=5678')));

        $exception = ConsoleSnapshot::fromArray($collector->capture())->exception;

        self::assertSame(
            [
                'Import failed: pin=[redacted]',
                'pin=[redacted]',
            ],
            [
                $exception?->getMessage(),
                $exception?->getPrevious()?->getMessage(),
            ],
            'Policy keys must be redacted at every level of the chain.',
        );
    }

    public function testIdentifierMatchesThePanel(): void
    {
        self::assertSame(
            'console',
            (new ConsoleCollector())->id(),
            'Collector ID must match the Console panel.',
        );
    }

    public function testShutdownClearsTheRecordedCommand(): void
    {
        $collector = new ConsoleCollector();

        $collector->startup();
        $collector->collectCommand(self::invocation());
        $collector->collectError(new RuntimeException('Import failed.'));
        $collector->collectExitCode(3);
        $collector->shutdown();

        self::assertNull(
            $collector->capture(),
            'A stopped collector must capture nothing.',
        );

        $collector->collectCommand(self::invocation());
        $collector->collectError(new RuntimeException('Ignored.'));
        $collector->collectExitCode(4);
        $collector->startup();

        self::assertNull(
            $collector->capture(),
            'Values recorded while stopped must be ignored.',
        );

        $collector->collectCommand(self::invocation());

        $snapshot = ConsoleSnapshot::fromArray($collector->capture());

        self::assertSame(
            0,
            $snapshot->exitCode,
            'Exit code must not leak into the next command.',
        );
        self::assertNull(
            $snapshot->exception,
            'Exception must not leak into the next command.',
        );
    }

    private static function invocation(): CommandInvocation
    {
        return new CommandInvocation(
            'app:import',
            'yii app:import --token=[redacted]',
            'App\\Command\\ImportCommand',
            ['file' => 'users.csv'],
            ['token' => '[redacted]'],
            '/app',
        );
    }
}
