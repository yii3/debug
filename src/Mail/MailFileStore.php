<?php

declare(strict_types=1);

namespace Yii3\Debug\Mail;

use Closure;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Yii3\Debug\Exception\Message;

use function array_flip;
use function basename;
use function bin2hex;
use function chmod;
use function date;
use function filemtime;
use function glob;
use function is_dir;
use function is_file;
use function preg_match;
use function random_bytes;
use function realpath;
use function strlen;
use function time;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;

/**
 * Stores the `.eml` files of captured mail messages and removes them once no retained capture refers to them.
 *
 * Only a name the store generates resolves, and only to a regular file directly inside the mail directory, so a name
 * read back from a manifest or a request never reaches a lease, a link, or a file the store did not write; removal and
 * reconciliation share that boundary. While a capture that stored files is in progress, the process holds a
 * {@see MailFileLease}, so no process reconciles those files away, however long the capture runs.
 */
final readonly class MailFileStore
{
    /**
     * Names the store generates: the send time and a random hexadecimal suffix of eight digits, or of sixteen digits
     * as written by development builds before the first release.
     */
    private const string FILE_NAME_PATTERN = '/^\d{8}-\d{6}-(?:[0-9a-f]{8}){1,2}\.eml$/D';
    /**
     * Age, in seconds, below which an unreferenced `.eml` file is kept, so a message persisted by a capture still in
     * progress is not deleted even when its process could not take a lease.
     */
    private const int ORPHAN_GRACE_PERIOD = 86_400;

    /**
     * Lease protecting the files this process stored for a capture it has not written yet.
     */
    private MailFileLease $lease;

    /**
     * Creates a mail-file store with its directory, permissions, and optional failure logger.
     *
     * @param string $path Directory holding the `.eml` files, already resolved from any alias.
     * @param int $dirMode Permission bits applied to the directory when it is created.
     * @param int|null $fileMode Permission bits applied to every written file, or `null` to keep the process umask.
     * @param LoggerInterface|null $logger Logger receiving a warning when a file cannot be written, or `null` to report
     * the failure only through the empty file name.
     */
    public function __construct(
        private string $path,
        private int $dirMode = 0o700,
        private int|null $fileMode = 0o600,
        private LoggerInterface|null $logger = null,
    ) {
        $this->lease = new MailFileLease($path);
    }

    /**
     * Freezes the files and the lease cutoff before publishing a capture.
     *
     * A concurrent capture still writing when its lease is checked protects its files through the cutoff. If it
     * already released its lease after committing, its files are covered by the manifest published next.
     *
     * @return Closure(iterable<string>): void Cleanup to run with the file names in the committed manifest.
     */
    public function prepareReconciliation(): Closure
    {
        $paths = glob($this->path . DIRECTORY_SEPARATOR . '*.eml');

        $cutoff = $this->lease->cutoff(time() - self::ORPHAN_GRACE_PERIOD);

        return function (iterable $referencedFiles) use ($paths, $cutoff): void {
            $this->lease->release();

            $referenced = array_flip([...$referencedFiles]);

            foreach ($paths === false ? [] : $paths as $path) {
                $file = basename($path);

                if (isset($referenced[$file]) || $this->resolve($file) === null) {
                    continue;
                }

                $modified = @filemtime($path);

                if ($modified !== false && $modified <= $cutoff) {
                    @unlink($path);
                }
            }
        };
    }

    /**
     * Reconciles a directory against a known set of references. Concurrent writers must prepare the scan before
     * committing with {@see prepareReconciliation()}.
     *
     * @param iterable<string> $referencedFiles File names referenced by the committed manifest.
     */
    public function reconcile(iterable $referencedFiles): void
    {
        ($this->prepareReconciliation())($referencedFiles);
    }

    /**
     * Ends protection for an abandoned capture without deleting files a committed capture may still reference.
     */
    public function releaseLease(): void
    {
        $this->lease->release();
    }

    /**
     * Deletes the `.eml` files of a capture that was evicted from history or never committed.
     *
     * The capture of this process is no longer in progress, so its lease ends. A name that does not resolve through
     * {@see resolve()} is skipped. A file that cannot be deleted is left for {@see reconcile()}.
     *
     * @param iterable<string> $files File names recorded by the capture.
     */
    public function remove(iterable $files): void
    {
        $this->lease->release();

        foreach ($files as $file) {
            $path = $this->resolve($file);

            if ($path !== null) {
                @unlink($path);
            }
        }
    }

    /**
     * Returns the path of a stored `.eml` file.
     *
     * @param string $file File name as recorded by the capture or requested by the client.
     *
     * @return string|null Path of the stored file, or `null` when the store never generates such a name, or no regular
     * file of that name, other than a symbolic link, lies directly inside the mail directory.
     */
    public function resolve(string $file): string|null
    {
        if (preg_match(self::FILE_NAME_PATTERN, $file) !== 1) {
            return null;
        }

        $path = $this->path . DIRECTORY_SEPARATOR . $file;

        return is_file($path) && realpath($path) === realpath($this->path) . DIRECTORY_SEPARATOR . $file
            ? $path
            : null;
    }

    /**
     * Writes one message to the mail directory under a new unique name.
     *
     * A failure, including a write that stores fewer bytes than the content holds, is logged and leaves no partial file
     * behind, so the capture keeps the message without a stored file. A mail directory another process creates at the
     * same moment is used as is. The process takes its lease before the first file of a capture; when it cannot, the
     * file is still written, protected by the grace period alone, and a warning is logged.
     *
     * @param string $content Message content, normally the RFC 5322 source of the sent message.
     *
     * @return string Name of the written file, or `''` when it could not be written.
     */
    public function write(string $content): string
    {
        $file = date('Ymd-His-') . bin2hex(random_bytes(4)) . '.eml';

        $path = $this->path . DIRECTORY_SEPARATOR . $file;

        try {
            if (!is_dir($this->path) && !$this->createDirectory()) {
                throw new RuntimeException(
                    Message::CAPTURED_MAIL_DIRECTORY_CREATE_FAILED->getMessage($this->path),
                );
            }

            $leased = $this->lease->acquire();

            if (
                @file_put_contents($path, $content, LOCK_EX) !== strlen($content)
                || ($this->fileMode !== null && !@chmod($path, $this->fileMode))
            ) {
                @unlink($path);

                throw new RuntimeException(
                    Message::CAPTURED_MAIL_FILE_PERSIST_FAILED->getMessage($path),
                );
            }
        } catch (RuntimeException $failure) {
            $this->logger?->warning($failure->getMessage(), ['category' => self::class]);

            return '';
        }

        if (!$leased) {
            $this->logger?->warning(
                Message::CAPTURED_MAIL_LEASE_FAILED->getMessage($this->path),
                ['category' => self::class],
            );
        }

        return $file;
    }

    /**
     * Creates the mail directory with its mode, accepting a directory another process created at the same moment.
     *
     * @return bool `true` when the directory exists; `false` when it could not be created or given its mode.
     */
    private function createDirectory(): bool
    {
        if (@mkdir($this->path, $this->dirMode, true)) {
            return @chmod($this->path, $this->dirMode);
        }

        return is_dir($this->path);
    }
}
