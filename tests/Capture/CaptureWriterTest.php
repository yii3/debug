<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Capture;

use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Storage\{RequestSummary, SnapshotStore};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Yii3\Debug\Capture\CaptureWriter;
use Yii3\Debug\Collector\{ConsoleCollector, DbCollector};
use Yii3\Debug\Console\CommandInvocation;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Tests\Support\TemporaryDirectory;

use function array_keys;

/**
 * Unit tests for {@see CaptureWriter} writing a capture with or without collectors and rotating the history.
 */
#[Group('capture')]
final class CaptureWriterTest extends TestCase
{
    private string $root = '';

    public function testWriteCapturesTheCollectorsAndCountsTheQueries(): void
    {
        $store = $this->store();

        $command = new ConsoleCollector();
        $db = new DbCollector();
        $coordinator = new CollectorCoordinator([$command, $db]);

        $coordinator->startup();
        $command->collectCommand(new CommandInvocation('app:sync', 'yii app:sync', 'App\\Sync', [], [], ''));
        $db->begin('SELECT 1', 1.0, [['file' => '/app/src/Sync.php', 'line' => 10]]);
        $db->end('SELECT 1', 1.5);
        $db->begin('SELECT 1', 2.0, [['file' => '/app/src/Sync.php', 'line' => 10]]);
        $db->end('SELECT 1', 2.5);

        (new CaptureWriter($store, new ToolbarOptions(excessiveCallerThreshold: 1), $coordinator))
            ->write(RequestSummary::create('sync')->withRequest('yii app:sync', 'CONSOLE', '', 1.0));

        $snapshot = $store->readSnapshot('sync');

        self::assertSame(
            ['console', 'db'],
            array_keys($snapshot->panels ?? []),
            'Every collector must be captured.',
        );
        self::assertSame(
            [2, 1],
            [$snapshot?->summary->sqlCount, $snapshot?->summary->excessiveCallersCount],
            'Summary must count the queries and their excessive callers.',
        );
    }

    public function testWriteRotatesTheHistory(): void
    {
        $store = $this->store();

        $writer = new CaptureWriter($store, new ToolbarOptions(historySize: 1));

        $writer->write(RequestSummary::create('first')->withRequest('yii app:first', 'CONSOLE', '', 1.0));
        $writer->write(RequestSummary::create('second')->withRequest('yii app:second', 'CONSOLE', '', 2.0));

        self::assertSame(
            ['second'],
            array_keys($store->loadManifest()),
            'History must keep the configured size.',
        );
    }

    public function testWriteWithoutCollectorsStoresTheSummaryAlone(): void
    {
        $store = $this->store();

        (new CaptureWriter($store, new ToolbarOptions()))
            ->write(RequestSummary::create('alone')->withRequest('yii app:alone', 'CONSOLE', 'developer', 1.0));

        $snapshot = $store->readSnapshot('alone');

        self::assertSame(
            ['yii app:alone', 'CONSOLE', 'developer', []],
            [$snapshot?->summary->url, $snapshot?->summary->method, $snapshot?->summary->ip, $snapshot?->panels],
            'Summary must be stored without panels.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-capture-writer-');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    private function store(): SnapshotStore
    {
        return new SnapshotStore("{$this->root}/snapshots", 0o700, 0o600);
    }
}
