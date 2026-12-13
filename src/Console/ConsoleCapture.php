<?php

declare(strict_types=1);

namespace Yii3\Debug\Console;

use Closure;
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Instrumentation\InstrumentationGuard;
use PHPForge\Debug\Storage\{RequestSummary, SnapshotStore};
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleErrorEvent, ConsoleTerminateEvent};
use Throwable;
use Yii3\Debug\Capture\{CaptureWriter, DeferredCapture};
use Yii3\Debug\Collector\ConsoleCollector;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Panel\Console\ConsoleMessage;

use function basename;
use function fnmatch;
use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function memory_get_peak_usage;
use function microtime;
use function str_replace;
use function uniqid;

/**
 * Captures console commands from the Symfony console events, the way the request middleware captures HTTP requests.
 *
 * The collectors start when a command starts, and the capture is handed to {@see DeferredCapture} when it ends, so log
 * and profiler flushes made after the command returned still reach it. It is written when the application dispatches
 * `Yiisoft\Yii\Console\Event\ApplicationShutdown` and, without that event, at PHP shutdown.
 *
 * Only the outermost command is captured: a command run from another command belongs to the capture of the command
 * that started it. A command whose name matches a skip pattern starts no collector, and an error raised before any
 * command started, such as an unknown command name, is not captured. A command given an invalid option or argument is
 * captured with that error, because the console application starts it before it validates the input.
 *
 * The manifest row uses the method `CONSOLE`, the redacted command line as its URL, the exit code as its status code,
 * and the name of the process owner, when `ext-posix` is available, in place of the client address.
 *
 * The exit code is the command result the console application reports, not the status the process exits with: a
 * console runner that receives an exception the application rethrows may exit with a code of its own. The start time,
 * the duration, and the peak memory of the row and of the Profiling panel are measured for the process, so in a process
 * that runs several captured commands they cover the work since the process started, not each command alone.
 */
final class ConsoleCapture
{
    /**
     * Command name patterns skipped by default: the console help and completion commands, the development server, and
     * the queue listeners, which run until they are stopped.
     *
     * @var list<string>
     */
    public const array DEFAULT_SKIP_COMMANDS = ['help', 'list', 'completion', '_complete', 'serve', 'queue:listen*'];
    /**
     * PHP error types that end the script, after which the process exit code is `255`.
     */
    private const int FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR
        | E_RECOVERABLE_ERROR;

    /**
     * Command being captured with the summary its capture is written for, or `null` while nothing is captured.
     *
     * @var array{command: Command, error?: ConsoleErrorEvent, summary: Closure(int): RequestSummary}|null
     */
    private array|null $active = null;
    /**
     * Commands started and not yet terminated, counting the command runs nested inside the outermost one.
     */
    private int $depth = 0;
    /**
     * Writer storing each capture with the console collectors.
     */
    private readonly CaptureWriter $writer;

    /**
     * Creates the console capture with its collectors, storage, and skip patterns.
     *
     * @param CollectorCoordinator $collectorCoordinator Coordinator owning the console collectors; a `console`
     * collector receives the command, its exception, and its exit code.
     * @param SnapshotStore $store Store the capture is written to.
     * @param ToolbarOptions $options Settings carrying the history size and the excessive-caller threshold.
     * @param DeferredCapture $deferredCapture Holder of the pending finalizer, shared with the shutdown listener.
     * @param CapturePolicy $capturePolicy Policy redacting the arguments and options of the command.
     * @param list<string> $skipCommands Command name patterns, with `*` matching any sequence of characters, that are
     * never captured. A pattern is matched against the name the command is registered under, not against an alias or
     * an abbreviation.
     */
    public function __construct(
        private readonly CollectorCoordinator $collectorCoordinator,
        SnapshotStore $store,
        ToolbarOptions $options,
        private readonly DeferredCapture $deferredCapture,
        private readonly CapturePolicy $capturePolicy = new CapturePolicy(),
        private readonly array $skipCommands = self::DEFAULT_SKIP_COMMANDS,
    ) {
        $this->writer = new CaptureWriter($store, $options, $collectorCoordinator);
    }

    /**
     * Starts capturing the outermost command, unless its name matches a skip pattern.
     *
     * A capture still pending from an earlier command of the same process is written first. The capture is armed with
     * a fallback, so a command that ends the script through `exit`, `dd()`, or a fatal error is still written at
     * shutdown; its exit code is then `255` after a fatal error and `0` otherwise, because PHP does not report the
     * status passed to `exit`.
     *
     * The command counts as started only once the pending capture was written and the collectors started, so a failure
     * of either leaves no command open: a later command is captured as the outermost one even when the failed command
     * never reports its termination.
     *
     * @param ConsoleCommandEvent $event Event the console application dispatches before running a command.
     *
     * @throws Throwable when the pending capture cannot be written or a collector cannot start.
     */
    public function onCommand(ConsoleCommandEvent $event): void
    {
        if ($this->depth > 0) {
            $this->depth++;

            return;
        }

        $this->deferredCapture->finalize();

        $this->depth++;

        $command = $event->getCommand();

        if ($command === null || $this->isSkipped($command->getName() ?? '')) {
            return;
        }

        $invocation = CommandInvocation::fromInput(
            $command,
            $event->getInput(),
            $this->capturePolicy,
            self::script(),
            self::workingDirectory(),
        );

        try {
            // The coordinator stops the collectors it started before rethrowing a startup failure.
            $this->collectorCoordinator->startup();
        } catch (Throwable $failure) {
            $this->depth--;

            throw $failure;
        }

        $this->collector()?->collectCommand($invocation);

        $tag = str_replace('.', '', uniqid('', true));
        $start = self::start();

        $summary = fn(int $exitCode): RequestSummary => $this->summary(
            $tag,
            $invocation->commandLine,
            $start,
            $exitCode,
        );

        $this->active = [
            'command' => $command,
            'summary' => $summary,
        ];

        $this->deferredCapture->arm(
            $this->finalizer(static fn(): RequestSummary => $summary(self::fallbackExitCode())),
        );
    }

    /**
     * Records the exception the captured command threw.
     *
     * An error of a nested command run, or one raised before a command started, is ignored.
     *
     * @param ConsoleErrorEvent $event Event the console application dispatches when a command fails.
     */
    public function onError(ConsoleErrorEvent $event): void
    {
        if ($this->depth !== 1 || $this->active === null || $event->getCommand() !== $this->active['command']) {
            return;
        }

        $this->active['error'] = $event;

        $this->collector()?->collectError($event->getError());
    }

    /**
     * Hands the capture of the outermost command to the shutdown phase once the command ended.
     *
     * Symfony rethrows an unsuppressed error after termination and derives the result from the exception code.
     * Otherwise the result comes from the terminate event, read when writing the capture so later listeners can
     * still change it.
     *
     * @param ConsoleTerminateEvent $event Event the console application dispatches after a command ran.
     *
     * @throws Throwable when a capture still pending cannot be written.
     */
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        if ($this->depth === 0) {
            return;
        }

        $this->depth--;

        $active = $this->active;

        if ($this->depth > 0 || $active === null) {
            return;
        }

        $this->active = null;

        $error = $active['error'] ?? null;
        $failureCode = null;

        if ($error !== null && $error->getExitCode() !== 0) {
            $code = $error->getError()->getCode();
            $failureCode = is_numeric($code) ? max(1, (int) $code) : 1;
        }

        $this->deferredCapture->disarm();
        $this->deferredCapture->defer(
            $this->finalizer(static fn(): RequestSummary => $active['summary']($failureCode ?? $event->getExitCode())),
        );
    }

    /**
     * Returns the collector receiving the command, or `null` when the configuration removed it.
     *
     * @return ConsoleCollector|null Registered `console` collector, or `null` when none is registered.
     */
    private function collector(): ConsoleCollector|null
    {
        $collector = $this->collectorCoordinator->collector('console');

        return $collector instanceof ConsoleCollector
            ? $collector
            : null;
    }

    /**
     * Returns the exit code of a command that ended the script before returning.
     *
     * @return int `255` when the last PHP error is fatal; `0` otherwise.
     */
    private static function fallbackExitCode(): int
    {
        $error = error_get_last();

        return $error !== null && ($error['type'] & self::FATAL_ERRORS) !== 0
            ? 255
            : 0;
    }

    /**
     * Builds the finalizer writing the capture for the summary it resolves, stopping the collectors even when the write
     * fails.
     *
     * @param Closure(): RequestSummary $summary Resolves the summary when the finalizer runs, so its timing covers the
     * work done until then.
     *
     * @return Closure(): void Finalizer handed to {@see DeferredCapture}.
     */
    private function finalizer(Closure $summary): Closure
    {
        return function () use ($summary): void {
            try {
                $this->writer->write($summary());
            } finally {
                (new InstrumentationGuard())->observe($this->collectorCoordinator->shutdown(...));
            }
        };
    }

    /**
     * Returns whether a command name matches a skip pattern.
     *
     * @param string $name Name the command is registered under.
     *
     * @return bool `true` when the command must not be captured; `false` otherwise.
     */
    private function isSkipped(string $name): bool
    {
        foreach ($this->skipCommands as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the name of the user the process runs as.
     *
     * @return string User name, or `''` when `ext-posix` is unavailable or the user is unknown.
     */
    private static function processOwner(): string
    {
        if (!function_exists('posix_getpwuid')) {
            return '';
        }

        $owner = posix_getpwuid(posix_geteuid());

        return $owner === false
                ? ''
                : $owner['name'];
    }

    /**
     * Returns the name of the entry script the process was started with.
     *
     * @return string Base name of the first process argument, or `''` when PHP reports none.
     */
    private static function script(): string
    {
        $arguments = $_SERVER['argv'] ?? null;
        $script = is_array($arguments) ? $arguments[0] ?? null : null;

        return is_string($script)
            ? basename($script)
            : '';
    }

    /**
     * Returns the start of the process, shared by the summary and the Profiling panel of every command it captures.
     *
     * @return float Process start, in seconds.
     */
    private static function start(): float
    {
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;

        return is_float($start) || is_int($start) ? $start : microtime(true);
    }

    /**
     * Builds the manifest row of the capture and hands the exit code to the `console` collector.
     *
     * @param string $tag Tag the capture is stored under.
     * @param string $commandLine Redacted command line, stored as the URL of the row.
     * @param float $start Process start, in seconds.
     * @param int $exitCode Exit code the command ended with.
     *
     * @return RequestSummary Summary carrying the command line, the `CONSOLE` method, the process owner, the exit
     * code, and the timing up to now.
     */
    private function summary(string $tag, string $commandLine, float $start, int $exitCode): RequestSummary
    {
        $this->collector()?->collectExitCode($exitCode);

        return RequestSummary::create($tag)
            ->withRequest(
                url: $commandLine,
                method: ConsoleMessage::METHOD->value,
                ip: self::processOwner(),
                time: $start,
            )
            ->withResponse($exitCode)
            ->withProfiling(microtime(true) - $start, memory_get_peak_usage(true));
    }

    /**
     * Returns the directory the command runs in.
     *
     * @return string Current working directory, or `''` when PHP cannot read it.
     */
    private static function workingDirectory(): string
    {
        $directory = getcwd();

        return $directory === false
            ? ''
            : $directory;
    }
}
