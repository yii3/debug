<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Capture;

use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Panel\Log\{LogRow, LogSnapshot};
use PHPForge\Debug\Panel\Mail\{MailEntry, MailSnapshot};
use PHPForge\Debug\Storage\{HydrationException, RequestSummary, SnapshotStore};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Xepozz\InternalMocker\MockerState;
use Yii3\Debug\Capture\CaptureWriter;
use Yii3\Debug\Collector\{ConsoleCollector, DbCollector, LogCollector, MailCollector};
use Yii3\Debug\Console\CommandInvocation;
use Yii3\Debug\Exception\Message as ErrorMessage;
use Yii3\Debug\Log\DebugLogTarget;
use Yii3\Debug\Mail\MailFileStore;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Tests\Support\Stubs\PayloadCollectorStub;
use Yii3\Debug\Tests\Support\TemporaryDirectory;
use Yiisoft\Log\Logger;
use Yiisoft\Mailer\Event\AfterSend;
use Yiisoft\Mailer\Message;

use function array_keys;
use function array_map;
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

    public function testThrowHydrationExceptionAndRemoveTheMailFilesWhenTheSnapshotCannotBeAssembled(): void
    {
        $store = $this->store();

        $mail = new MailCollector(new MailFileStore("{$this->root}/mail"));
        $coordinator = new CollectorCoordinator([$mail, new PayloadCollectorStub('db', ['own' => true])]);

        $coordinator->startup();
        $mail->collect(new AfterSend(new Message(from: 'a@example.com', to: 'b@example.com', textBody: 'Body')));

        $file = $mail->mailFiles()[0] ?? '';

        self::assertFileExists(
            "{$this->root}/mail/{$file}",
            'The message must have been stored.',
        );

        try {
            (new CaptureWriter($store, new ToolbarOptions(), $coordinator))->write(RequestSummary::create('invalid'));

            self::fail('The replacement Database payload must be rejected.');
        } catch (HydrationException) {
            self::assertSame(
                [],
                glob("{$this->root}/mail/*"),
                'The unsaved mail file and the lease must be removed.',
            );
            self::assertSame(
                [],
                $store->loadManifest(),
                'Nothing may be committed.',
            );
        }
    }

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

    public function testWriteCountsTheMessagesWhoseFileCouldNotBeStored(): void
    {
        $store = $this->store();

        $blocker = "{$this->root}/blocker";

        file_put_contents($blocker, 'not a directory');

        $target = new DebugLogTarget();
        $logger = new Logger([$target]);
        $mail = new MailCollector(new MailFileStore("{$blocker}/mail", logger: $logger));
        $coordinator = new CollectorCoordinator([new LogCollector($target, $logger), $mail]);

        $coordinator->startup();
        $mail->collect(new AfterSend(new Message(from: 'a@example.com', to: 'b@example.com', textBody: 'Body')));

        (new CaptureWriter($store, new ToolbarOptions(), $coordinator))
            ->write(RequestSummary::create('mail')->withRequest('/contact', 'POST', '127.0.0.1', 2.0));

        $snapshot = $store->readSnapshot('mail');

        self::assertSame(
            [
                1,
                [],
            ],
            [
                $snapshot?->summary->mailCount,
                $snapshot?->summary->mailFiles,
            ],
            'History must count the message without recording a file.',
        );
        self::assertSame(
            [''],
            array_map(
                static fn(MailEntry $entry): string => $entry->getFile(),
                MailSnapshot::fromArray($snapshot->panels['mail'] ?? null, '$.panels.mail')->entries(),
            ),
            'Mail panel must keep the message without a file.',
        );
        self::assertContains(
            ErrorMessage::CAPTURED_MAIL_DIRECTORY_CREATE_FAILED->getMessage("{$blocker}/mail"),
            array_map(
                static fn(LogRow $row): string => $row->message,
                LogSnapshot::fromArray($snapshot->panels['log'] ?? null, '$.panels.log')->entries(),
            ),
            'Logs must explain the missing file.',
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
        file_put_contents("{$mail}/20261212-150022-0000000f.eml", 'orphan');
        touch("{$mail}/20261212-150022-0000000f.eml", $start - 1);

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
            "{$mail}/20261212-150022-0000000f.eml",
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
