<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Console;

use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Panel\Log\LogSnapshot;
use PHPForge\Debug\Storage\{DebugSnapshot, SnapshotStore};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleErrorEvent, ConsoleTerminateEvent};
use Symfony\Component\Console\Output\BufferedOutput;
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Collector\{ConsoleCollector, LogCollector};
use PHPForge\Debug\Panel\Console\ConsoleSnapshot;
use Yii3\Debug\Console\ConsoleCapture;
use Yii3\Debug\Log\DebugLogTarget;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Tests\Support\{ConsoleApplicationFactory, TemporaryDirectory};
use Yii3\Debug\Tests\Support\Stubs\Console\{ErrorLoggingListenerStub, RejectingCommandStub};
use Yiisoft\Log\Logger;

use function array_key_first;

/**
 * End-to-end tests for {@see ConsoleCapture} pinning which views of a failed command redact the exception text.
 *
 * Console redaction covers the Console panel and the rebuilt command line. Text the application logs is stored as
 * logged, only its PSR-3 context passes through the capture policy.
 */
#[Group('console')]
final class ConsoleCaptureDiagnosticsTest extends TestCase
{
    private string $root = '';

    public function testExceptionTextTheApplicationLogsStaysRawInLogs(): void
    {
        $target = new DebugLogTarget();
        $logger = new Logger([$target]);
        $store = new SnapshotStore("{$this->root}/snapshots", 0o700, 0o600);
        $deferredCapture = new DeferredCapture(static function (callable $shutdown): void {});
        $capture = new ConsoleCapture(
            new CollectorCoordinator([new LogCollector($target, $logger), new ConsoleCollector()]),
            $store,
            new ToolbarOptions(),
            $deferredCapture,
        );
        $errorListener = new ErrorLoggingListenerStub($logger, ['password' => 'context-secret']);

        ConsoleApplicationFactory::create(
            [
                ConsoleCommandEvent::class => [$capture->onCommand(...)],
                ConsoleErrorEvent::class => [$capture->onError(...), $errorListener(...)],
                ConsoleTerminateEvent::class => [$capture->onTerminate(...)],
            ],
            [new RejectingCommandStub()],
        )->run(ConsoleApplicationFactory::input('app:reject'), new BufferedOutput());

        $deferredCapture->finalize();

        $snapshot = $store->readSnapshot(array_key_first($store->loadManifest()) ?? '');

        self::assertInstanceOf(
            DebugSnapshot::class,
            $snapshot,
            'Capture must be stored.',
        );

        $console = ConsoleSnapshot::fromArray($snapshot->panels['console'] ?? null);
        $logs = LogSnapshot::fromArray($snapshot->panels['log'] ?? null, '$.panels.log')->entries();

        self::assertSame(
            'Rejected password=[redacted]',
            $console->exception?->getMessage(),
            'Console panel must redact the sensitive assignment.',
        );
        self::assertCount(
            1,
            $logs,
            'The application must have logged the error once.',
        );
        self::assertStringContainsString(
            RejectingCommandStub::MESSAGE,
            $logs[0]->message,
            'Logs must keep the message text as logged.',
        );
        self::assertSame(
            '[redacted]',
            $logs[0]->context['password'] ?? null,
            'Logs must redact the sensitive context key.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-console-diagnostics-');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }
}
