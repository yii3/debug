<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Capture;

use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Storage\{RequestSummary, SnapshotStore};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Xepozz\InternalMocker\MockerState;
use Yii3\Debug\Capture\CaptureWriter;
use Yii3\Debug\Collector\{ConsoleCollector, DbCollector, MailCollector};
use Yii3\Debug\Console\CommandInvocation;
use Yii3\Debug\Mail\MailFileStore;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Tests\Support\TemporaryDirectory;
use Yiisoft\Mailer\Event\AfterSend;
use Yiisoft\Mailer\Message;

use function array_keys;
use function file_put_contents;
use function glob;
use function time;
use function touch;

use const DIRECTORY_SEPARATOR;

/**
 * Unit tests for {@see CaptureWriter} writing a capture with or without collectors, rotating the history, and keeping
 * the mail files of a capture still in progress.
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

    public function testWriteKeepsTheMailFilesOfACaptureStillInProgress(): void
    {
        $store = $this->store();

        $start = time() - 90_000;

        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'time',
            [],
            $start,
        );

        $command = new MailCollector(new MailFileStore("{$this->root}/mail"));

        $command->startup();
        $command->collect(new AfterSend(new Message(from: 'a@example.com', to: 'b@example.com', textBody: 'Body')));

        $file = $command->mailFiles()[0] ?? '';

        touch("{$this->root}/mail/{$file}", $start);

        $request = new CollectorCoordinator([new MailCollector(new MailFileStore("{$this->root}/mail"))]);

        $request->startup();

        (new CaptureWriter($store, new ToolbarOptions(), $request))
            ->write(RequestSummary::create('request')->withRequest('/contact', 'POST', '127.0.0.1', 2.0));

        self::assertFileExists(
            "{$this->root}/mail/{$file}",
            'A capture still in progress must keep its file.',
        );

        (new CaptureWriter($store, new ToolbarOptions(), new CollectorCoordinator([$command])))
            ->write(RequestSummary::create('command')->withRequest('yii app:report', 'CONSOLE', '', 1.0));

        self::assertSame(
            [$file],
            $store->readSnapshot('command')?->summary->mailFiles,
            'The capture must record its file once written.',
        );
        self::assertFileExists(
            "{$this->root}/mail/{$file}",
            'The recorded file must remain downloadable.',
        );
    }

    public function testWriteKeepsTheMailOfACommandPublishedDuringTheLeaseScan(): void
    {
        $store = $this->store();

        $mail = "{$this->root}/mail";

        $start = time() - 90_000;

        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'time',
            [],
            $start,
        );

        $command = new MailCollector(new MailFileStore($mail));
        $commandWriter = new CaptureWriter($store, new ToolbarOptions(), new CollectorCoordinator([$command]));

        $command->startup();
        $command->collect(new AfterSend(new Message(from: 'a@example.com', to: 'b@example.com', textBody: 'Body')));

        $file = $command->mailFiles()[0] ?? '';

        touch("{$mail}/{$file}", $start);
        file_put_contents("{$mail}/orphan.eml", 'orphan');
        touch("{$mail}/orphan.eml", $start - 1);

        // Publish the command and release its lease just before the request enumerates the leases.
        $publishing = false;

        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'glob',
            [$mail . DIRECTORY_SEPARATOR . '*.lease'],
            static function (string $pattern) use (&$publishing, $commandWriter): array|false {
                if (!$publishing) {
                    $publishing = true;

                    $commandWriter->write(RequestSummary::create('command'));
                }

                return glob($pattern);
            },
        );

        $request = new CollectorCoordinator([new MailCollector(new MailFileStore($mail))]);

        $request->startup();

        (new CaptureWriter($store, new ToolbarOptions(), $request))->write(RequestSummary::create('request'));

        self::assertSame(
            [$file],
            $store->loadManifest()['command']->mailFiles ?? null,
            'The command must have published the file during the scan.',
        );
        self::assertFileExists(
            "{$mail}/{$file}",
            'A mail file protected first by a lease and then by the manifest must survive.',
        );
        self::assertFileDoesNotExist(
            "{$mail}/orphan.eml",
            'Reconciliation must still remove a genuinely abandoned file.',
        );
        self::assertSame(
            [],
            glob("{$mail}/*.lease"),
            'Both published captures must have released their leases.',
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
