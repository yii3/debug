<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Console;

use PDOException;
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Storage\{DebugSnapshot, RequestSummary, SnapshotStore, StorageException};
use PHPUnit\Framework\Attributes\{
    DataProviderExternal,
    Group,
    RequiresOperatingSystemFamily,
    RequiresPhpExtension,
};
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleErrorEvent, ConsoleTerminateEvent};
use Symfony\Component\Console\Input\{ArgvInput, ArrayInput};
use PHPForge\Debug\Panel\Console\ConsoleSnapshot;
use Symfony\Component\Console\Output\BufferedOutput;
use Xepozz\InternalMocker\MockerState;
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Collector\ConsoleCollector;
use Yii3\Debug\Console\ConsoleCapture;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Tests\Provider\ConsoleCaptureProvider;
use Yii3\Debug\Tests\Support\Stubs\Console\{
    ExitCodeCommandStub,
    FailingCommandStub,
    GreetCommandStub,
    NestedCommandStub,
};
use Yii3\Debug\Tests\Support\{ConsoleApplicationFactory, TemporaryDirectory};
use Yii3\Debug\Tests\Support\Stubs\FailingStartupCollectorStub;

use function array_key_exists;
use function array_keys;
use function array_values;
use function file_get_contents;
use function getcwd;
use function glob;
use function is_string;
use function microtime;
use function posix_geteuid;
use function posix_getpwuid;
use function touch;

/**
 * Unit tests for {@see ConsoleCapture} capturing console commands from the events of a Symfony console application.
 *
 * {@see ConsoleCaptureProvider} for test case data providers.
 */
#[Group('console')]
final class ConsoleCaptureTest extends TestCase
{
    private ConsoleCollector $collector;
    private DeferredCapture $deferredCapture;
    private string $root = '';
    /**
     * Server entries replaced by a test, restored afterwards.
     *
     * @var array<string, mixed>
     */
    private array $server = [];
    /**
     * Shutdown fallbacks the deferred capture registered.
     *
     * @var list<callable(): void>
     */
    private array $shutdown = [];
    private SnapshotStore $store;

    /**
     * @param array{type: int, message: string, file: string, line: int}|null $error Last PHP error.
     * @param int $exitCode Expected exit code.
     */
    #[DataProviderExternal(ConsoleCaptureProvider::class, 'lastErrors')]
    public function testArmedCaptureExitCodeFollowsTheLastError(array|null $error, int $exitCode): void
    {
        MockerState::addCondition(
            'Yii3\\Debug\\Console',
            'error_get_last',
            [],
            $error,
        );

        $capture = $this->consoleCapture();

        $capture->onCommand(self::commandEvent(new GreetCommandStub()));

        $this->runShutdown();

        self::assertSame(
            [['yii app:greet World', $exitCode]],
            $this->rows(),
            'Exit code must follow the type of the last PHP error.',
        );
    }

    public function testArmedCaptureIsWrittenWhenTheScriptEndsInsideTheCommand(): void
    {
        $capture = $this->consoleCapture();

        $capture->onCommand(self::commandEvent(new GreetCommandStub()));

        $this->runShutdown();

        self::assertSame(
            [['yii app:greet World', 0]],
            $this->rows(),
            'A script ending inside the command must still be captured as exit code 0.',
        );
        self::assertSame(
            0,
            $this->snapshot()->exitCode,
            'Console panel must receive the fallback exit code.',
        );
    }

    public function testCaptureWithoutConsoleCollectorStillWritesTheRow(): void
    {
        $capture = new ConsoleCapture(
            new CollectorCoordinator([]),
            $this->store,
            new ToolbarOptions(),
            $this->deferredCapture,
        );

        self::application($capture)->run(self::input('app:fail'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            [['yii app:fail', 1]],
            $this->rows(),
            'Row must not depend on the Console panel.',
        );
        self::assertSame(
            [],
            $this->store->readSnapshot($this->tags()[0] ?? '')?->panels,
            'A removed collector must leave no panel.',
        );
    }

    public function testCollectorStartupFailureLeavesNoCommandOpen(): void
    {
        $capture = new ConsoleCapture(
            new CollectorCoordinator([$this->collector, new FailingStartupCollectorStub()]),
            $this->store,
            new ToolbarOptions(),
            $this->deferredCapture,
        );

        $command = new GreetCommandStub();

        try {
            $capture->onCommand(self::commandEvent($command));

            self::fail('The collector startup must fail.');
        } catch (RuntimeException $failure) {
            self::assertSame(
                FailingStartupCollectorStub::MESSAGE,
                $failure->getMessage(),
                'The startup failure must be rethrown.',
            );
        }

        self::assertNull(
            $this->collector->capture(),
            'Collectors started before the failure must be stopped.',
        );
        self::assertSame(
            [],
            $this->shutdown,
            'A command that failed to start must arm nothing.',
        );

        $capture->onCommand(self::commandEvent($command));
        $capture->onTerminate(self::terminateEvent($command, 0));

        $this->deferredCapture->finalize();

        self::assertSame(
            [['yii app:greet World', 0]],
            $this->rows(),
            'The next command must be captured as the outermost one.',
        );
    }

    public function testCommandGivenAnInvalidOptionIsCapturedWithTheError(): void
    {
        self::application($this->consoleCapture())->run(
            self::input('app:greet', '--unknown=hunter2'),
            new BufferedOutput(),
        );

        $this->deferredCapture->finalize();

        self::assertSame(
            [['yii app:greet World', 1]],
            $this->rows(),
            'The command must be captured without the rejected option.',
        );
        self::assertSame(
            'The "--unknown" option does not exist.',
            $this->snapshot()->exception?->getMessage(),
            'Console panel must receive the input error.',
        );
    }

    public function testErrorsOfOtherCommandsAreIgnored(): void
    {
        $greet = new GreetCommandStub();
        $other = new ExitCodeCommandStub();

        $capture = $this->consoleCapture();

        $capture->onCommand(self::commandEvent($greet));
        $capture->onError(self::errorEvent($other));
        $capture->onError(self::errorEvent(null));
        $capture->onCommand(self::commandEvent($greet));
        $capture->onError(self::errorEvent($greet));
        $capture->onTerminate(self::terminateEvent($greet, 0));
        $capture->onTerminate(self::terminateEvent($greet, 0));

        $this->deferredCapture->finalize();

        self::assertNull(
            $this->snapshot()->exception,
            'Errors of another, an unknown, or a nested command must be ignored.',
        );
    }

    public function testErrorsWhileNothingIsCapturedAreIgnored(): void
    {
        $capture = $this->consoleCapture();

        $capture->onError(self::errorEvent(null));
        $capture->onCommand(new ConsoleCommandEvent(null, new ArrayInput([]), new BufferedOutput()));
        $capture->onError(self::errorEvent(null));
        $capture->onTerminate(self::terminateEvent(new GreetCommandStub(), 1));

        $this->deferredCapture->finalize();

        self::assertSame(
            [],
            $this->shutdown,
            'An event without a command must arm nothing.',
        );
        self::assertSame(
            [],
            $this->rows(),
            'An event without a command must capture nothing.',
        );
    }

    public function testExitCodeBecomesTheStatusCode(): void
    {
        self::application($this->consoleCapture())->run(self::input('app:exit'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            [['yii app:exit', 3]],
            $this->rows(),
            'Status code must be the exit code.',
        );
        self::assertSame(
            3,
            $this->snapshot()->exitCode,
            'Console panel must receive the exit code.',
        );
    }

    public function testExitCodeChangedAfterTerminationIsStoredByTheShutdownFallback(): void
    {
        $capture = $this->consoleCapture();

        $command = new GreetCommandStub();

        $terminate = self::terminateEvent($command, 130);

        $capture->onCommand(self::commandEvent($command));
        $capture->onTerminate($terminate);
        $terminate->setExitCode(143);

        $this->runShutdown();

        self::assertSame(
            [['yii app:greet World', 143]],
            $this->rows(),
            'Status code must be the exit code the event reports at shutdown.',
        );
        self::assertSame(
            143,
            $this->snapshot()->exitCode,
            'Console panel must receive the final exit code.',
        );
    }

    public function testExitCodeSetByALaterTerminateListenerIsStored(): void
    {
        $capture = $this->consoleCapture();

        $application = ConsoleApplicationFactory::create(
            [
                ConsoleCommandEvent::class => [$capture->onCommand(...)],
                ConsoleTerminateEvent::class => [
                    $capture->onTerminate(...),
                    static function (ConsoleTerminateEvent $event): void {
                        $event->setExitCode(2);
                    },
                ],
            ],
            [new ExitCodeCommandStub()],
        );

        $returned = $application->run(self::input('app:exit'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            2,
            $returned,
            'Application must return the code the later listener set.',
        );
        self::assertSame(
            [['yii app:exit', 2]],
            $this->rows(),
            'Status code must be the code the application returned.',
        );
        self::assertSame(
            2,
            $this->snapshot()->exitCode,
            'Console panel must receive the code the application returned.',
        );
    }

    #[DataProviderExternal(ConsoleCaptureProvider::class, 'errorExitCodes')]
    public function testFailedCommandKeepsTheApplicationExitCodeAfterTermination(int|string|null $code, int $expected): void
    {
        $capture = $this->consoleCapture();
        $application = ConsoleApplicationFactory::create(
            [
                ConsoleCommandEvent::class => [$capture->onCommand(...)],
                ConsoleErrorEvent::class => [
                    $capture->onError(...),
                    static function (ConsoleErrorEvent $event) use ($code): void {
                        if (is_string($code)) {
                            $event->setError(
                                new class ($code) extends PDOException {
                                    public function __construct(string $code)
                                    {
                                        parent::__construct('Driver error.');

                                        $this->code = $code;
                                    }
                                },
                            );
                        } elseif ($code !== null) {
                            $event->setExitCode($code);
                        }
                    },
                ],
                ConsoleTerminateEvent::class => [
                    $capture->onTerminate(...),
                    static function (ConsoleTerminateEvent $event): void {
                        $event->setExitCode(2);
                    },
                ],
            ],
            [new FailingCommandStub()],
        );

        $returned = $application->run(self::input('app:fail'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            $expected,
            $returned,
            'Only a suppressed error lets the terminate listener decide the return code.',
        );
        self::assertSame(
            [['yii app:fail', $returned]],
            $this->rows(),
            'History must report the actual application result.',
        );
        self::assertSame(
            $returned,
            $this->snapshot()->exitCode,
            'The Console panel must match the application result.',
        );
    }

    public function testFailedCommandRecordsItsException(): void
    {
        self::application($this->consoleCapture())->run(self::input('app:fail'), new BufferedOutput());

        $this->deferredCapture->finalize();

        $snapshot = $this->snapshot();

        self::assertSame(
            [['yii app:fail', 1]],
            $this->rows(),
            'A failed command must end with exit code 1.',
        );
        self::assertSame(
            [RuntimeException::class, 'Import failed.'],
            [$snapshot->exception?->getClass(), $snapshot->exception?->getMessage()],
            'Console panel must receive the exception.',
        );
    }

    public function testFailedPendingCaptureLeavesNoCommandOpen(): void
    {
        $capture = $this->consoleCapture();

        $command = new GreetCommandStub();

        $this->deferredCapture->defer(
            static function (): never {
                throw new RuntimeException('Prior capture failed.');
            },
        );

        try {
            $capture->onCommand(self::commandEvent($command));

            self::fail(
                'The pending capture must fail.',
            );
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Prior capture failed.',
                $failure->getMessage(),
                'The write failure must be rethrown.',
            );
        }

        for ($run = 0; $run < 2; $run++) {
            $capture->onCommand(self::commandEvent($command));
            $capture->onTerminate(self::terminateEvent($command, $run));

            $this->deferredCapture->finalize();
        }

        self::assertSame(
            [
                [
                    'yii app:greet World',
                    1,
                ],
                [
                    'yii app:greet World',
                    0,
                ],
            ],
            $this->rows(),
            'Both later commands must be captured.',
        );
    }

    public function testFinalizationStopsTheCollectorsEvenWhenTheWriteFails(): void
    {
        $blocked = "{$this->root}/blocked";

        touch($blocked);

        $capture = new ConsoleCapture(
            new CollectorCoordinator([$this->collector]),
            new SnapshotStore("{$blocked}/snapshots", 0o700, 0o600),
            new ToolbarOptions(),
            $this->deferredCapture,
        );

        self::application($capture)->run(self::input('app:greet'), new BufferedOutput());

        try {
            $this->deferredCapture->finalize();

            self::fail(
                'The write must fail.',
            );
        } catch (StorageException) {
            self::assertNull(
                $this->collector->capture(),
                'Collectors must stop after a failed write.',
            );
        }
    }

    public function testNestedCommandRunsBelongToTheOutermostCapture(): void
    {
        self::application($this->consoleCapture())->run(self::input('app:outer'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            [
                [
                    'yii app:outer',
                    0,
                ],
            ],
            $this->rows(),
            'Only the outermost command must be captured.',
        );
        self::assertNull(
            $this->snapshot()->exception,
            'A failure the outer command handled must not be recorded.',
        );
    }

    public function testPendingCaptureIsWrittenBeforeTheNextCommandStarts(): void
    {
        $application = self::application($this->consoleCapture());

        $application->run(self::input('app:greet'), new BufferedOutput());

        self::assertSame(
            [],
            $this->rows(),
            'A finished command must wait for the shutdown phase.',
        );

        $application->run(self::input('app:exit'), new BufferedOutput());

        self::assertSame(
            [
                [
                    'yii app:greet World',
                    0,
                ],
            ],
            $this->rows(),
            'The next command must write the pending capture first.',
        );

        $this->deferredCapture->finalize();

        self::assertSame(
            [
                [
                    'yii app:exit',
                    3,
                ],
                [
                    'yii app:greet World',
                    0,
                ],
            ],
            $this->rows(),
            'Both commands must be captured separately.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('posix')]
    public function testProcessOwnerIsEmptyWhenTheUserIsUnknown(): void
    {
        MockerState::addCondition(
            'Yii3\\Debug\\Console',
            'posix_getpwuid',
            [posix_geteuid()],
            false,
        );

        self::application($this->consoleCapture())->run(self::input('app:exit'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            '',
            $this->summary()->ip,
            'Owner must stay empty for an unknown user.',
        );
    }

    public function testProcessOwnerIsEmptyWithoutPosix(): void
    {
        MockerState::addCondition(
            'Yii3\\Debug\\Console',
            'function_exists',
            ['posix_getpwuid'],
            false,
        );

        self::application($this->consoleCapture())->run(self::input('app:exit'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            '',
            $this->summary()->ip,
            'Owner must stay empty without the POSIX extension.',
        );
    }

    /**
     * @param mixed $start Value of the `REQUEST_TIME_FLOAT` server entry.
     */
    #[DataProviderExternal(ConsoleCaptureProvider::class, 'processStarts')]
    public function testRowStartsAtTheProcessStart(mixed $start, float|null $expected): void
    {
        $this->replaceServer('REQUEST_TIME_FLOAT', $start);

        $before = microtime(true);

        self::application($this->consoleCapture())->run(self::input('app:exit'), new BufferedOutput());

        $this->deferredCapture->finalize();

        $time = $this->summary()->time;

        if ($expected !== null) {
            self::assertSame(
                $expected,
                $time,
                'Row must start at the process start.',
            );

            return;
        }

        self::assertGreaterThanOrEqual(
            $before,
            $time,
            'Without a process start, the row must start when the command starts.',
        );
    }

    /**
     * @param mixed $arguments Value of the `argv` server entry.
     */
    #[DataProviderExternal(ConsoleCaptureProvider::class, 'scripts')]
    public function testRowUrlStartsWithTheEntryScript(mixed $arguments, string $url): void
    {
        $this->replaceServer('argv', $arguments);

        self::application($this->consoleCapture())->run(self::input('app:exit'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            $url,
            $this->summary()->url,
            'Command line must start with the base name of the entry script.',
        );
    }

    public function testSkippedCommandStartsNoCollector(): void
    {
        $capture = $this->consoleCapture(['app:gr*', 'list']);
        $application = self::application($capture);

        $application->run(self::input('app:exit'), new BufferedOutput());
        $application->run(self::input('list'), new BufferedOutput());
        $application->run(self::input('app:greet'), new BufferedOutput());

        self::assertNull(
            $this->collector->capture(),
            'A skipped command must not start the collectors.',
        );

        $this->deferredCapture->finalize();

        self::assertSame(
            [['yii app:exit', 3]],
            $this->rows(),
            'Skipped commands must not be captured.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('posix')]
    public function testSucceededCommandIsWrittenWithItsRedactedInput(): void
    {
        $application = self::application($this->consoleCapture());

        $application->run(self::input('app:greet', 'Ann', '--secret=hunter2'), new BufferedOutput());

        self::assertSame(
            [],
            $this->rows(),
            'The capture must wait for the shutdown phase.',
        );

        $this->deferredCapture->finalize();
        $this->runShutdown();

        $summary = $this->summary();
        $owner = posix_getpwuid(posix_geteuid());

        self::assertSame(
            [
                [
                    'yii app:greet Ann --secret=[redacted]',
                    0,
                ],
            ],
            $this->rows(),
            'Exactly one row must be written, the disarmed fallback included.',
        );
        self::assertSame(
            [
                'CONSOLE',
                $owner === false ? '' : $owner['name'],
                false,
            ],
            [
                $summary->method,
                $summary->ip,
                $summary->ajax,
            ],
            'Row must describe a console command run by the process owner.',
        );
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]+$/',
            $summary->tag,
            'Tag must be dot-free.',
        );
        self::assertGreaterThanOrEqual(
            0.0,
            $summary->processingTime,
            'Duration must not be negative.',
        );
        self::assertLessThan(
            86_400.0,
            $summary->processingTime,
            'Duration must be measured from the process start.',
        );
        self::assertSame(
            ['name' => 'Ann', 'extra' => []],
            $this->snapshot()->arguments(),
            'Console panel must carry the arguments.',
        );
        self::assertSame(
            ['secret' => '[redacted]'],
            $this->snapshot()->options(),
            'Console panel must carry the redacted options.',
        );
        self::assertSame(
            getcwd(),
            $this->snapshot()->workingDirectory,
            'Console panel must carry the working directory.',
        );
        self::assertNull(
            $this->collector->capture(),
            'Collectors must stop once the capture is written.',
        );

        $files = glob("{$this->root}/snapshots/*");

        foreach ($files === false ? [] : $files as $file) {
            self::assertStringNotContainsString(
                'hunter2',
                (string) file_get_contents($file),
                'No stored file may contain the secret.',
            );
        }
    }

    public function testTerminateWithoutCommandIsIgnored(): void
    {
        $capture = $this->consoleCapture();

        $capture->onTerminate(self::terminateEvent(new GreetCommandStub(), 0));

        self::application($capture)->run(self::input('app:outer'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            [['yii app:outer', 0]],
            $this->rows(),
            'An unmatched terminate event must not unbalance the nesting of later commands.',
        );
    }

    public function testUnknownCommandIsNotCaptured(): void
    {
        self::application($this->consoleCapture())->run(self::input('zzz:missing'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            [],
            $this->shutdown,
            'A command that never started must arm nothing.',
        );
        self::assertSame(
            [],
            $this->rows(),
            'An error before any command started must not be captured.',
        );
    }

    public function testWorkingDirectoryIsEmptyWhenUnreadable(): void
    {
        MockerState::addCondition(
            'Yii3\\Debug\\Console',
            'getcwd',
            [],
            false,
        );

        self::application($this->consoleCapture())->run(self::input('app:exit'), new BufferedOutput());

        $this->deferredCapture->finalize();

        self::assertSame(
            '',
            $this->snapshot()->workingDirectory,
            'An unreadable directory must be stored empty.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-console-');
        $this->collector = new ConsoleCollector();
        $this->deferredCapture = new DeferredCapture(
            function (callable $shutdown): void {
                $this->shutdown[] = $shutdown;
            },
        );
        $this->store = new SnapshotStore("{$this->root}/snapshots", 0o700, 0o600);

        $this->replaceServer('argv', ['./yii']);
    }

    protected function tearDown(): void
    {
        foreach ($this->server as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        TemporaryDirectory::remove($this->root);
    }

    private static function application(ConsoleCapture $capture): Application
    {
        return ConsoleApplicationFactory::create(
            [
                ConsoleCommandEvent::class => [$capture->onCommand(...)],
                ConsoleErrorEvent::class => [$capture->onError(...)],
                ConsoleTerminateEvent::class => [$capture->onTerminate(...)],
            ],
            [
                new ExitCodeCommandStub(),
                new FailingCommandStub(),
                new GreetCommandStub(),
                new NestedCommandStub(),
            ],
        );
    }

    /**
     * Builds the event dispatched before the command runs, with the input bound to the command definition.
     */
    private static function commandEvent(GreetCommandStub $command): ConsoleCommandEvent
    {
        return ConsoleApplicationFactory::commandEvent($command, ConsoleApplicationFactory::input('app:greet'));
    }

    /**
     * @param list<string> $skipCommands Command name patterns that are never captured.
     */
    private function consoleCapture(array $skipCommands = ConsoleCapture::DEFAULT_SKIP_COMMANDS): ConsoleCapture
    {
        return new ConsoleCapture(
            new CollectorCoordinator([$this->collector]),
            $this->store,
            new ToolbarOptions(),
            $this->deferredCapture,
            new CapturePolicy(),
            $skipCommands,
        );
    }

    private static function errorEvent(GreetCommandStub|ExitCodeCommandStub|null $command): ConsoleErrorEvent
    {
        return new ConsoleErrorEvent(
            new ArrayInput([]),
            new BufferedOutput(),
            new RuntimeException('Failed.'),
            $command,
        );
    }

    private static function input(string ...$arguments): ArgvInput
    {
        return ConsoleApplicationFactory::input(...$arguments);
    }

    private function replaceServer(string $key, mixed $value): void
    {
        if (!array_key_exists($key, $this->server)) {
            $this->server[$key] = $_SERVER[$key] ?? null;
        }

        if ($value === null) {
            unset($_SERVER[$key]);

            return;
        }

        $_SERVER[$key] = $value;
    }

    /**
     * Returns the URL and the status code of every row, newest first.
     *
     * @return list<array{string, int}>
     */
    private function rows(): array
    {
        $rows = [];

        foreach ($this->store->loadManifest() as $summary) {
            $rows[] = [
                $summary->url,
                $summary->statusCode,
            ];
        }

        return $rows;
    }

    private function runShutdown(): void
    {
        foreach ($this->shutdown as $shutdown) {
            $shutdown();
        }
    }

    private function snapshot(): ConsoleSnapshot
    {
        $snapshot = $this->store->readSnapshot($this->tags()[0] ?? '');

        self::assertInstanceOf(
            DebugSnapshot::class,
            $snapshot,
            'Capture must be stored.',
        );

        return ConsoleSnapshot::fromArray($snapshot->panels['console'] ?? null);
    }

    private function summary(): RequestSummary
    {
        $summary = array_values($this->store->loadManifest())[0] ?? null;

        self::assertInstanceOf(
            RequestSummary::class,
            $summary,
            'Row must be stored.',
        );

        return $summary;
    }

    /**
     * @return list<string>
     */
    private function tags(): array
    {
        return array_keys($this->store->loadManifest());
    }

    private static function terminateEvent(GreetCommandStub $command, int $exitCode): ConsoleTerminateEvent
    {
        return new ConsoleTerminateEvent(
            $command,
            new ArrayInput([]),
            new BufferedOutput(),
            $exitCode,
        );
    }
}
