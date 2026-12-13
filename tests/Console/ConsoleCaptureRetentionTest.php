<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Console;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Panel\Log\{LogRow, LogSnapshot};
use PHPForge\Debug\Storage\{DebugSnapshot, SnapshotStore};
use PHPUnit\Framework\Attributes\{Group, IgnoreDeprecations};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleErrorEvent, ConsoleTerminateEvent};
use Symfony\Component\Console\Output\BufferedOutput;
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Collector\{ConsoleCollector, LogCollector, ProfilingCollector};
use Yii3\Debug\Console\ConsoleCapture;
use Yii3\Debug\Log\DebugLogTarget;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Profiling\DebugProfilerTarget;
use Yii3\Debug\Tests\Support\{ConsoleApplicationFactory, PackageConfiguration, TemporaryDirectory};
use Yii3\Debug\Tests\Support\Stubs\Console\CallbackCommandStub;
use Yiisoft\Di\{Container, ContainerConfig};
use Yiisoft\Log\Logger;
use Yiisoft\Profiler\Profiler;

use function array_key_first;
use function array_map;
use function count;

/**
 * Integration tests for {@see ConsoleCapture} with the capture-only log and profiler targets the package configures.
 */
#[Group('console')]
#[IgnoreDeprecations('Yiisoft\\\\Profiler\\\\Message::context\\(\\)')]
final class ConsoleCaptureRetentionTest extends TestCase
{
    /**
     * Messages and spans produced in each phase.
     */
    private const int VOLUME = 4096;

    private DeferredCapture $deferredCapture;
    private Logger $logger;
    private DebugLogTarget $logTarget;
    private Profiler $profiler;
    private DebugProfilerTarget $profilerTarget;
    private string $root = '';
    private SnapshotStore $store;

    public function testTargetsRetainNothingOutsideACapturedCommand(): void
    {
        $application = $this->application();

        $this->work('idle');

        self::assertSame(
            [
                0,
                0,
            ],
            $this->retained(),
            'A process that never started a capture must retain nothing.',
        );

        $application->run(ConsoleApplicationFactory::input('queue:listen'), new BufferedOutput());

        self::assertSame(
            [
                0,
                0,
            ],
            $this->retained(),
            'A skipped command must retain nothing.',
        );

        $application->run(ConsoleApplicationFactory::input('app:work'), new BufferedOutput());

        self::assertSame(
            [
                self::VOLUME,
                self::VOLUME,
            ],
            $this->retained(),
            'A captured command must retain its messages and spans until the capture is written.',
        );

        $this->deferredCapture->finalize();

        self::assertSame(
            [
                0,
                0,
            ],
            $this->retained(),
            'Writing the capture must release its messages and spans.',
        );

        $this->work('after');

        self::assertSame(
            [
                0,
                0,
            ],
            $this->retained(),
            'Nothing may be retained after the capture was written.',
        );

        $snapshot = $this->store->readSnapshot(array_key_first($this->store->loadManifest()) ?? '');

        self::assertInstanceOf(
            DebugSnapshot::class,
            $snapshot,
            'Only the captured command must be stored.',
        );
        self::assertCount(
            1,
            $this->store->loadManifest(),
            'The skipped command must leave no row.',
        );

        $messages = array_map(
            static fn(LogRow $row): string => $row->message,
            LogSnapshot::fromArray($snapshot->panels['log'] ?? null, '$.panels.log')->entries(),
        );

        self::assertSame(
            [self::VOLUME, 'app:work-0', 'app:work-' . (self::VOLUME - 1)],
            [count($messages), $messages[0] ?? null, $messages[self::VOLUME - 1] ?? null],
            'Logs must hold every message of the command in order and nothing from the other phases.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-console-retention-');

        $definitions = PackageConfiguration::serviceDefinitions('collectors', PackageConfiguration::params());

        $container = new Container(
            ContainerConfig::create()->withDefinitions(
                [
                    DebugLogTarget::class => $definitions[DebugLogTarget::class] ?? null,
                    DebugProfilerTarget::class => $definitions[DebugProfilerTarget::class] ?? null,
                ],
            ),
        );

        $logTarget = $container->get(DebugLogTarget::class);
        $profilerTarget = $container->get(DebugProfilerTarget::class);

        self::assertInstanceOf(
            DebugLogTarget::class,
            $logTarget,
            'Container must build the log target.',
        );
        self::assertInstanceOf(
            DebugProfilerTarget::class,
            $profilerTarget,
            'Container must build the profiler target.',
        );

        $this->logTarget = $logTarget;
        $this->profilerTarget = $profilerTarget;
        $this->logger = new Logger([$this->logTarget]);
        $this->profiler = new Profiler(new NullLogger(), [$this->profilerTarget]);
        $this->store = new SnapshotStore("{$this->root}/snapshots", 0o700, 0o600);
        $this->deferredCapture = new DeferredCapture(static function (callable $shutdown): void {});
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    private function application(): Application
    {
        $capture = new ConsoleCapture(
            new CollectorCoordinator(
                [
                    new LogCollector($this->logTarget, $this->logger),
                    new ProfilingCollector($this->profiler, $this->profilerTarget),
                    new ConsoleCollector(),
                ],
            ),
            $this->store,
            new ToolbarOptions(),
            $this->deferredCapture,
            new CapturePolicy(),
        );

        return ConsoleApplicationFactory::create(
            [
                ConsoleCommandEvent::class => [$capture->onCommand(...)],
                ConsoleErrorEvent::class => [$capture->onError(...)],
                ConsoleTerminateEvent::class => [$capture->onTerminate(...)],
            ],
            [
                new CallbackCommandStub('queue:listen', fn() => $this->work('queue:listen')),
                new CallbackCommandStub('app:work', fn() => $this->work('app:work')),
            ],
        );
    }

    /**
     * @return array{int, int} Number of log messages and profiler spans the targets retain.
     */
    private function retained(): array
    {
        $this->logger->flush();

        return [count($this->logTarget->messages()), count($this->profilerTarget->messages())];
    }

    /**
     * Logs messages and records spans named `{$prefix}-{index}`, flushing both to the targets.
     */
    private function work(string $prefix): void
    {
        for ($index = 0; $index < self::VOLUME; $index++) {
            $this->logger->info("{$prefix}-{$index}");
            $this->profiler->begin("{$prefix}-{$index}");
            $this->profiler->end("{$prefix}-{$index}");
        }

        $this->logger->flush();
        $this->profiler->flush();
    }
}
