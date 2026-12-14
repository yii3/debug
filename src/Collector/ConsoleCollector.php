<?php

declare(strict_types=1);

namespace Yii3\Debug\Collector;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\CollectorInterface;
use Throwable;
use Yii3\Debug\Console\CommandInvocation;
use PHPForge\Debug\Panel\Console\{ConsoleMessage, ConsoleSnapshot};

/**
 * Captures the console command a capture describes for the Console panel.
 *
 * {@see \Yii3\Debug\Console\ConsoleCapture} feeds the collector from the Symfony console events: the redacted
 * invocation when the command starts, the exception when it fails, and the exit code when it ends. The collector keeps
 * nothing while it is stopped.
 */
final class ConsoleCollector implements CollectorInterface
{
    /**
     * Exception the command threw, or `null` when it threw none.
     */
    private Throwable|null $error = null;
    /**
     * Exit code the command returned.
     */
    private int $exitCode = 0;
    /**
     * Invocation of the command being captured, or `null` before the command started.
     */
    private CommandInvocation|null $invocation = null;
    /**
     * Whether the collector is capturing for the current command.
     */
    private bool $started = false;

    /**
     * Creates the collector with the policy redacting the exception messages.
     *
     * @param CapturePolicy $capturePolicy Policy redacting the sensitive assignments in the message of every exception
     * of the chain; the container passes the application policy.
     */
    public function __construct(private readonly CapturePolicy $capturePolicy = new CapturePolicy()) {}

    /**
     * Encodes the captured command into the Console panel payload.
     *
     * @return array<string, mixed>|null Encoded Console panel payload; `null` when the collector never started or no
     * command was recorded.
     */
    public function capture(): array|null
    {
        if ($this->started === false || $this->invocation === null) {
            return null;
        }

        return ConsoleSnapshot::capture(
            $this->invocation->command,
            $this->invocation->commandLine,
            $this->invocation->handler,
            $this->invocation->arguments,
            $this->invocation->options,
            $this->exitCode,
            $this->error,
            $this->invocation->workingDirectory,
            $this->capturePolicy,
        )->jsonSerialize();
    }

    /**
     * Records the command about to run.
     *
     * @param CommandInvocation $invocation Redacted invocation of the command.
     */
    public function collectCommand(CommandInvocation $invocation): void
    {
        if ($this->started) {
            $this->invocation = $invocation;
        }
    }

    /**
     * Records the exception the command threw.
     *
     * @param Throwable $error Exception reported by the console application.
     */
    public function collectError(Throwable $error): void
    {
        if ($this->started) {
            $this->error = $error;
        }
    }

    /**
     * Records the exit code the command ended with.
     *
     * @param int $exitCode Exit code reported by the console application.
     */
    public function collectExitCode(int $exitCode): void
    {
        if ($this->started) {
            $this->exitCode = $exitCode;
        }
    }

    /**
     * Returns the stable identifier of this collector.
     *
     * @return string Stable ID pairing this collector with its panel.
     */
    public function id(): string
    {
        return ConsoleMessage::ID->value;
    }

    /**
     * Stops capturing and clears the recorded command, its exception, and its exit code.
     */
    public function shutdown(): void
    {
        $this->started = false;
        $this->error = null;
        $this->exitCode = 0;
        $this->invocation = null;
    }

    /**
     * Starts capturing; nothing is left from a previous command, because stopping clears it.
     */
    public function startup(): void
    {
        $this->started = true;
    }
}
