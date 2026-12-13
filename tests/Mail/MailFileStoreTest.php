<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Mail;

use ArrayIterator;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Xepozz\InternalMocker\MockerState;
use Yii3\Debug\Exception\Message;
use Yii3\Debug\Mail\MailFileStore;
use Yii3\Debug\Tests\Support\Stubs\RecordingLoggerStub;
use Yii3\Debug\Tests\Support\TemporaryDirectory;

use function chmod;
use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function function_exists;
use function glob;
use function is_link;
use function mkdir;
use function posix_geteuid;
use function scandir;
use function symlink;
use function time;
use function touch;
use function umask;

use const DIRECTORY_SEPARATOR;

/**
 * Unit tests for {@see MailFileStore} writing, resolving, removing, and reconciling captured `.eml` files.
 */
final class MailFileStoreTest extends TestCase
{
    /**
     * Name in the sixteen-digit format of the development builds before the first release.
     */
    private const string LEGACY = '20260819-154950-0123456789abcdef.eml';
    /**
     * Name in the format the store generates.
     */
    private const string STORED = '20261212-150022-0000000a.eml';

    private string $root = '';

    public function testReconcileAndRemoveEndTheLeaseOfThisProcess(): void
    {
        $mail = "{$this->root}/mail";

        $store = new MailFileStore($mail);

        $store->write('first');

        $leases = glob("{$mail}/*.lease");

        self::assertIsArray(
            $leases,
            'Mail directory must be listed.',
        );
        self::assertCount(
            1,
            $leases,
            'Storing a file must take the lease.',
        );

        $store->reconcile([]);

        self::assertSame(
            [],
            glob("{$mail}/*.lease"),
            'Reconciliation must end the lease.',
        );

        $file = $store->write('second');

        $store->remove([$file]);

        self::assertSame(
            [],
            glob("{$mail}/*.lease"),
            'Removal must end the lease.',
        );
    }

    public function testReconcileDeletesTheFilesOfAnEndedCaptureOnceItsLeaseAged(): void
    {
        $mail = "{$this->root}/mail";

        $start = time() - 90_000;

        mkdir($mail);
        file_put_contents("{$mail}/" . self::STORED, 'stored');
        touch("{$mail}/" . self::STORED, $start);
        file_put_contents("{$mail}/{$start}-0123456789abcdef.lease", '');

        (new MailFileStore($mail))->reconcile([]);

        self::assertSame(
            [],
            glob("{$mail}/*"),
            'The unlocked lease and the aged file of an ended process must be deleted.',
        );
    }

    public function testReconcileKeepsReferencedAndFreshFilesAndRemovesAgedOrphans(): void
    {
        $mail = "{$this->root}/mail";

        $names = [
            'referenced' => '20261212-150022-0000000a.eml',
            'orphan' => '20261212-150022-0000000b.eml',
            'boundary' => '20261212-150022-0000000c.eml',
            'fresh' => '20261212-150022-0000000d.eml',
            'legacy' => self::LEGACY,
            'unrelated' => 'notes.eml',
        ];

        mkdir($mail);
        file_put_contents("{$this->root}/outside.eml", 'outside');

        do {
            $now = time();

            foreach ($names as $name) {
                file_put_contents("{$mail}/{$name}", $name);
            }

            file_put_contents("{$mail}/aged.txt", 'aged');

            touch("{$mail}/{$names['referenced']}", $now - 90_000);
            touch("{$mail}/{$names['orphan']}", $now - 90_000);
            touch("{$mail}/{$names['boundary']}", $now - 86_400);
            touch("{$mail}/{$names['fresh']}", $now - 86_399);
            touch("{$mail}/{$names['legacy']}", $now - 90_000);
            touch("{$mail}/{$names['unrelated']}", $now - 90_000);
            touch("{$mail}/aged.txt", $now - 90_000);

            (new MailFileStore($mail))->reconcile(new ArrayIterator([$names['referenced'], '../outside.eml']));
        } while (time() !== $now);

        clearstatcache();

        self::assertFileExists(
            "{$mail}/{$names['referenced']}",
            'Referenced mail must survive.',
        );
        self::assertFileDoesNotExist(
            "{$mail}/{$names['orphan']}",
            'Aged orphan must be removed.',
        );
        self::assertFileDoesNotExist(
            "{$mail}/{$names['boundary']}",
            'Mail exactly at the cutoff must be removed.',
        );
        self::assertFileExists(
            "{$mail}/{$names['fresh']}",
            'Mail inside the grace period must survive.',
        );
        self::assertFileDoesNotExist(
            "{$mail}/{$names['legacy']}",
            'Aged orphan with a legacy name must be removed.',
        );
        self::assertFileExists(
            "{$mail}/{$names['unrelated']}",
            'An `.eml` file the store did not name must survive.',
        );
        self::assertFileExists(
            "{$mail}/aged.txt",
            'Only `.eml` files are reconciled.',
        );
        self::assertFileExists(
            "{$this->root}/outside.eml",
            'Files outside the mail directory are never touched.',
        );
    }

    public function testReconcileKeepsTheFilesOfACaptureStillInProgress(): void
    {
        $mail = "{$this->root}/mail";
        $start = time() - 90_000;

        MockerState::addCondition('Yii3\\Debug\\Mail', 'time', [], $start);

        $running = new MailFileStore($mail);
        $file = $running->write('running');

        touch("{$mail}/{$file}", $start);
        file_put_contents("{$mail}/" . self::STORED, 'before');
        touch("{$mail}/" . self::STORED, $start - 1);

        (new MailFileStore($mail))->reconcile([]);

        self::assertFileExists(
            "{$mail}/{$file}",
            'A file stored since the running lease started must survive.',
        );
        self::assertFileDoesNotExist(
            "{$mail}/" . self::STORED,
            'An aged orphan stored before the lease started must be removed.',
        );
        self::assertNotNull(
            $running->resolve($file),
            'The running capture must still resolve its file.',
        );
    }

    public function testReconcileWithoutMailDirectoryDoesNothing(): void
    {
        $mail = "{$this->root}/missing";

        (new MailFileStore($mail))->reconcile([]);

        self::assertDirectoryDoesNotExist(
            $mail,
            'Reconciliation must not create the directory.',
        );
    }

    public function testRemoveDeletesListedFilesAndSkipsUnsafeOrUnknownNames(): void
    {
        $mail = "{$this->root}/mail";

        $first = '20261212-150022-0000000a.eml';
        $second = '20261212-150022-0000000b.eml';

        mkdir($mail);
        file_put_contents("{$mail}/{$first}", 'first');
        file_put_contents("{$mail}/{$second}", 'second');
        file_put_contents("{$mail}/notes.eml", 'notes');
        file_put_contents("{$mail}/1797087622-02303db18be0a962.lease", '');
        file_put_contents("{$this->root}/outside.eml", 'outside');

        (new MailFileStore($mail))->remove(
            [$first, '../outside.eml', '20261212-150022-0000000c.eml', 'notes.eml', '1797087622-02303db18be0a962.lease'],
        );

        self::assertFileDoesNotExist(
            "{$mail}/{$first}",
            'Listed file must be removed.',
        );
        self::assertFileExists(
            "{$mail}/{$second}",
            'Unlisted file must survive.',
        );
        self::assertFileExists(
            "{$mail}/notes.eml",
            'A file the store did not name must survive.',
        );
        self::assertFileExists(
            "{$mail}/1797087622-02303db18be0a962.lease",
            'A lease file must survive.',
        );
        self::assertFileExists(
            "{$this->root}/outside.eml",
            'Path traversal must not reach outside files.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testRemoveLeavesSymbolicLinksAndTheirTargetsInPlace(): void
    {
        $mail = "{$this->root}/mail";

        mkdir($mail);
        file_put_contents("{$this->root}/outside", 'outside');
        symlink("{$this->root}/outside", "{$mail}/" . self::STORED);

        (new MailFileStore($mail))->remove([self::STORED]);

        self::assertTrue(
            is_link("{$mail}/" . self::STORED),
            'A link must not be removed.',
        );
        self::assertFileExists(
            "{$this->root}/outside",
            'The link target must survive.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testResolveRejectsSymbolicLinks(): void
    {
        $mail = "{$this->root}/mail";

        $inside = '20261212-150022-0000000b.eml';
        $outside = '20261212-150022-0000000c.eml';

        mkdir($mail);
        file_put_contents("{$mail}/" . self::STORED, 'stored');
        file_put_contents("{$this->root}/outside", 'outside');
        symlink("{$mail}/" . self::STORED, "{$mail}/{$inside}");
        symlink("{$this->root}/outside", "{$mail}/{$outside}");

        $store = new MailFileStore($mail);

        self::assertNull(
            $store->resolve($inside),
            'A link to a stored file must not resolve.',
        );
        self::assertNull(
            $store->resolve($outside),
            'A link leaving the mail directory must not resolve.',
        );
    }

    public function testResolveReturnsPathOfStoredFileOnly(): void
    {
        $mail = "{$this->root}/mail";

        mkdir($mail);
        mkdir("{$mail}/20261212-150022-0000000d.eml");
        file_put_contents("{$mail}/" . self::STORED, 'stored');
        file_put_contents("{$mail}/" . self::LEGACY, 'legacy');
        file_put_contents("{$mail}/notes.eml", 'notes');
        file_put_contents("{$mail}/1797087622-02303db18be0a962.lease", '');
        file_put_contents("{$this->root}/outside.eml", 'outside');

        $store = new MailFileStore($mail);

        self::assertSame(
            $mail . DIRECTORY_SEPARATOR . self::STORED,
            $store->resolve(self::STORED),
            'Stored file must resolve inside the mail directory.',
        );
        self::assertSame(
            $mail . DIRECTORY_SEPARATOR . self::LEGACY,
            $store->resolve(self::LEGACY),
            'A file with a legacy name must resolve.',
        );

        $rejected = [
            '../outside.eml' => 'Traversal',
            '20261212-150022-0000000c.eml' => 'Unknown file',
            '..' => 'Parent directory',
            'notes.eml' => 'A file the store did not name',
            '1797087622-02303db18be0a962.lease' => 'A lease file',
            '20261212-150022-0000000d.eml' => 'A directory',
            'x' . self::STORED => 'A prefixed name',
            self::STORED . '.txt' => 'A suffixed name',
            self::STORED . "\n" => 'A name with a trailing line break',
            '20261212-150022-0000000A.eml' => 'An uppercase suffix',
            '20261212-150022-0123456789ab.eml' => 'A twelve-digit suffix',
        ];

        foreach ($rejected as $name => $case) {
            self::assertNull(
                $store->resolve($name),
                "{$case} must not resolve.",
            );
        }
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testResolveThroughALinkedMailDirectory(): void
    {
        $real = "{$this->root}/real";
        $mail = "{$this->root}/mail";

        mkdir($real);
        file_put_contents("{$real}/" . self::STORED, 'stored');
        symlink($real, $mail);

        self::assertSame(
            $mail . DIRECTORY_SEPARATOR . self::STORED,
            (new MailFileStore($mail))->resolve(self::STORED),
            'A linked mail directory must still resolve its files.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testWriteAppliesConfiguredModesDespiteRestrictiveUmask(): void
    {
        $mail = "{$this->root}/nested/mail";

        $previous = umask(0o077);

        try {
            $file = (new MailFileStore($mail, 0o750, 0o640))->write('content');
        } finally {
            umask($previous);
        }

        clearstatcache();

        self::assertSame(
            0o750,
            fileperms($mail) & 0o777,
            'Directory mode must be applied.',
        );
        self::assertSame(
            0o640,
            fileperms("{$mail}/{$file}") & 0o777,
            'File mode must be applied.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testWriteAppliesDefaultModesAndKeepsUmaskModeWhenFileModeIsNull(): void
    {
        $mail = "{$this->root}/mail";

        $previous = umask(0o022);

        try {
            $default = (new MailFileStore($mail))->write('content');
            $file = (new MailFileStore($mail, fileMode: null))->write('content');
        } finally {
            umask($previous);
        }

        clearstatcache();

        self::assertSame(
            0o700,
            fileperms($mail) & 0o777,
            'Default directory mode must be `0700`.',
        );
        self::assertSame(
            0o600,
            fileperms("{$mail}/{$default}") & 0o777,
            'Default file mode must be `0600`.',
        );
        self::assertSame(
            0o644,
            fileperms("{$mail}/{$file}") & 0o777,
            'Umask must decide the file mode.',
        );
    }

    public function testWriteLogsAndReturnsEmptyNameWhenDirectoryCannotBeCreated(): void
    {
        $blocker = "{$this->root}/blocker";

        file_put_contents($blocker, 'not a directory');

        $logger = new RecordingLoggerStub();

        $file = (new MailFileStore("{$blocker}/mail", logger: $logger))->write('content');

        self::assertSame(
            '',
            $file,
            'Failed write must yield no file name.',
        );
        self::assertSame(
            [
                [
                    LogLevel::WARNING,
                    Message::CAPTURED_MAIL_DIRECTORY_CREATE_FAILED->getMessage("{$blocker}/mail"),
                    ['category' => MailFileStore::class],
                ],
            ],
            $logger->records,
            'Failure must be logged once as a warning.',
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testWriteLogsAndReturnsEmptyNameWhenFileCannotBeWritten(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions are not enforced for the root user.');
        }

        $mail = "{$this->root}/mail";

        mkdir($mail);
        chmod($mail, 0o500);

        $logger = new RecordingLoggerStub();

        try {
            $file = (new MailFileStore($mail, fileMode: null, logger: $logger))->write('content');
            $silent = (new MailFileStore($mail))->write('content');
        } finally {
            chmod($mail, 0o700);
        }

        self::assertSame(
            '',
            $file,
            'Failed write must yield no file name.',
        );
        self::assertSame(
            '',
            $silent,
            'Failure without a logger must also yield no file name.',
        );
        self::assertSame(
            ['.', '..'],
            scandir($mail),
            'No partial file may remain.',
        );
        self::assertCount(
            1,
            $logger->records,
            'Failure must be logged once.',
        );
        self::assertSame(
            LogLevel::WARNING,
            $logger->records[0][0],
            'Failure must be logged as a warning.',
        );
        self::assertStringStartsWith(
            'Unable to persist captured mail file: ' . $mail . DIRECTORY_SEPARATOR,
            $logger->records[0][1],
            'Warning must name the file path.',
        );
    }

    public function testWriteLogsAndReturnsEmptyNameWhenOnlyPartOfTheContentIsWritten(): void
    {
        // Reports three of the seven bytes as written; without a file mode, no later step notices the missing file.
        MockerState::addCondition('Yii3\\Debug\\Mail', 'file_put_contents', [], 3, true);

        $mail = "{$this->root}/mail";
        $logger = new RecordingLoggerStub();

        $file = (new MailFileStore($mail, fileMode: null, logger: $logger))->write('content');

        self::assertSame(
            '',
            $file,
            'A short write must yield no file name.',
        );
        self::assertSame(
            [],
            glob("{$mail}/*.eml"),
            'No partial file may remain.',
        );
        self::assertCount(
            1,
            $logger->records,
            'Failure must be logged once.',
        );
        self::assertStringStartsWith(
            'Unable to persist captured mail file: ' . $mail . DIRECTORY_SEPARATOR,
            $logger->records[0][1],
            'Warning must name the file path.',
        );
    }

    public function testWriteLogsAWarningWhenTheLeaseCannotBeTaken(): void
    {
        MockerState::addCondition('Yii3\\Debug\\Mail', 'flock', [], false, true);

        $mail = "{$this->root}/mail";
        $logger = new RecordingLoggerStub();

        $file = (new MailFileStore($mail, logger: $logger))->write('content');

        self::assertSame(
            'content',
            file_get_contents("{$mail}/{$file}"),
            'The message must still be stored.',
        );
        self::assertSame(
            [
                [
                    LogLevel::WARNING,
                    Message::CAPTURED_MAIL_LEASE_FAILED->getMessage($mail),
                    ['category' => MailFileStore::class],
                ],
            ],
            $logger->records,
            'Missing lease must be logged once as a warning.',
        );
    }

    public function testWriteStoresContentInADirectoryAnotherProcessCreatedConcurrently(): void
    {
        $mail = "{$this->root}/mail";

        // The other process creates the directory between the existence check and this process's attempt.
        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'mkdir',
            [$mail, 0o700, true],
            static fn(string $directory, int $mode, bool $recursive): bool => !mkdir($directory, $mode, $recursive),
        );

        $logger = new RecordingLoggerStub();

        $file = (new MailFileStore($mail, logger: $logger))->write('content');

        self::assertSame(
            'content',
            file_get_contents("{$mail}/{$file}"),
            'The message must be stored in the directory the other process created.',
        );
        self::assertSame(
            [],
            $logger->records,
            'A concurrently created directory is not a failure.',
        );
    }

    public function testWriteStoresContentUnderGeneratedName(): void
    {
        $mail = "{$this->root}/mail";

        $file = (new MailFileStore($mail))->write('Subject: hello');

        self::assertMatchesRegularExpression(
            '/^\d{8}-\d{6}-[0-9a-f]{8}\.eml$/',
            $file,
            'Name must carry the send time and an eight-digit random suffix.',
        );
        self::assertSame(
            'Subject: hello',
            file_get_contents("{$mail}/{$file}"),
            'Content must be written verbatim.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-mail-store-');
    }

    protected function tearDown(): void
    {
        // Mock traces keep unfinished leases open until the next test, preventing deletion on Windows.
        MockerState::resetState();
        TemporaryDirectory::remove($this->root);
    }
}
