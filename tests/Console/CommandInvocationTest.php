<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Console;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\{ArgvInput, ArrayInput, InputInterface, InputOption};
use Yii3\Debug\Console\CommandInvocation;
use Yii3\Debug\Tests\Provider\CommandInvocationProvider;
use Yii3\Debug\Tests\Support\ConsoleApplicationFactory;
use Yii3\Debug\Tests\Support\Stubs\Console\GreetCommandStub;

/**
 * Unit tests for {@see CommandInvocation} redacting the input of a console command and rebuilding its command line.
 *
 * {@see CommandInvocationProvider} for test case data providers.
 */
#[Group('console')]
final class CommandInvocationTest extends TestCase
{
    public function testCombinedShortcutsKeepEveryPassedOptionRedacted(): void
    {
        self::assertSame(
            [
                'secret' => '[redacted]',
                'times' => '1',
                'verbose' => true,
                'no-interaction' => true,
            ],
            self::invocation(new ArgvInput(['yii', 'app:greet', '-vt1', '-nshunter2']))->options,
            'Every combined option must be kept in definition order, the secret redacted.',
        );
    }

    /**
     * @param list<string> $arguments Process arguments after the entry script.
     * @param string $commandLine Expected redacted command line.
     */
    #[DataProviderExternal(CommandInvocationProvider::class, 'commandLines')]
    public function testCommandLineIsRebuiltFromTheRedactedInput(array $arguments, string $commandLine): void
    {
        self::assertSame(
            $commandLine,
            self::invocation(new ArgvInput(['yii', ...$arguments]))->commandLine,
            'Command line must be rebuilt from the bound input.',
        );
    }

    public function testDuplicateAliasesVisitTheNextCombinedShortcutOnce(): void
    {
        $command = new GreetCommandStub();

        $command->addOption('example', 'x|x', InputOption::VALUE_NONE);

        $input = new class (['yii', '-xt1'], $command->getDefinition()) extends ArgvInput {
            public int $visits = 0;

            /**
             * @param string|array<array-key, mixed> $values
             */
            public function hasParameterOption(string|array $values, bool $onlyParams = false): bool
            {
                if ($values === '-xt') {
                    $this->visits++;
                }

                return parent::hasParameterOption($values, $onlyParams);
            }
        };

        $invocation = CommandInvocation::fromInput($command, $input, new CapturePolicy());

        self::assertSame(
            ['times' => '1', 'example' => true],
            $invocation->options,
            'Both combined options must be retained in definition order.',
        );
        self::assertSame(
            1,
            $input->visits,
            'Repeated aliases must not repeat the same prefix search.',
        );
    }

    public function testInvocationCarriesTheRedactedArgumentsAndPassedOptions(): void
    {
        $invocation = self::invocation(new ArgvInput(['yii', 'app:greet', 'Ann', '-p', 'hunter2', '--no-color']));

        self::assertSame(
            'app:greet',
            $invocation->command,
            'Command must be named as registered.',
        );
        self::assertSame(
            GreetCommandStub::class,
            $invocation->handler,
            'Handler must be the command class.',
        );
        self::assertSame(
            ['name' => 'Ann', 'extra' => []],
            $invocation->arguments,
            'Arguments must exclude the command name.',
        );
        self::assertSame(
            ['secret' => '[redacted]', 'color' => false],
            $invocation->options,
            'Only passed options must be kept, redacted.',
        );
        self::assertSame(
            '/app',
            $invocation->workingDirectory,
            'Working directory must be kept.',
        );
    }

    public function testNonScalarOptionValueIsWrittenAsAnEmptyToken(): void
    {
        self::assertSame(
            "yii app:greet World --tag=''",
            self::invocation(new ArrayInput(['command' => 'app:greet', '--tag' => [['nested']]]))->commandLine,
            'Nested value must not reach the command line.',
        );
    }

    public function testNonStringScalarValuesAreWrittenAsText(): void
    {
        self::assertSame(
            'yii app:greet Ann 7 2.5 --times=3',
            self::invocation(
                new ArrayInput(['command' => 'app:greet', 'name' => 'Ann', 'extra' => [7, 2.5], '--times' => 3]),
            )->commandLine,
            'Numbers must be written as their text.',
        );
    }

    public function testPolicyKeysRedactArgumentsByName(): void
    {
        $invocation = self::invocation(
            new ArgvInput(['yii', 'app:greet', 'Ann', 'x']),
            new CapturePolicy(['name', 'extra']),
        );

        self::assertSame(
            'yii app:greet [redacted] [redacted]',
            $invocation->commandLine,
            'Redacted arguments must keep the placeholder unquoted.',
        );
        self::assertSame(
            ['name' => '[redacted]', 'extra' => '[redacted]'],
            $invocation->arguments,
            'Stored arguments must be redacted.',
        );
    }

    public function testScriptIsOmittedWhenEmpty(): void
    {
        self::assertSame(
            'app:greet World',
            self::invocation(new ArgvInput(['yii', 'app:greet']), script: '')->commandLine,
            'Line must start with the command name.',
        );
    }

    private static function invocation(
        InputInterface $input,
        CapturePolicy $capturePolicy = new CapturePolicy(),
        string $script = 'yii',
    ): CommandInvocation {
        $input->setInteractive(false);

        $event = ConsoleApplicationFactory::commandEvent(new GreetCommandStub(), $input);
        $command = $event->getCommand();

        self::assertNotNull(
            $command,
            'Event must carry the command.',
        );

        return CommandInvocation::fromInput($command, $event->getInput(), $capturePolicy, $script, '/app');
    }
}
