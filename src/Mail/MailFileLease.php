<?php

declare(strict_types=1);

namespace Yii3\Debug\Mail;

use function basename;
use function bin2hex;
use function fclose;
use function min;
use function random_bytes;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_SH;
use const PHP_INT_MIN;

/**
 * Keeps the `.eml` files a process stores for a capture it has not written yet from being reconciled by any process.
 *
 * The lease is an empty `.lease` file in the mail directory, named after the time it was taken, that the process keeps
 * locked until its capture is written. The operating system drops the lock when the process ends, so the lease of a
 * process that died stops protecting anything and is deleted once it is older than the reconciliation cutoff.
 */
final class MailFileLease
{
    /**
     * Extension of the lease files.
     */
    private const string EXTENSION = '.lease';

    /**
     * Path of the lease file this process holds, or of the last one it released.
     */
    private string $file = '';
    /**
     * Locked handle of the lease file this process holds, or `null` while it holds none.
     *
     * @var resource|null
     */
    private mixed $handle = null;

    /**
     * Creates the lease for the given mail directory.
     *
     * @param string $directory Directory holding the `.eml` files, already resolved from any alias.
     */
    public function __construct(private readonly string $directory) {}

    /**
     * Takes the lease, unless this process already holds it.
     *
     * Take it before storing a file, so the file is never older than the lease protecting it. A lease file that could
     * not be locked is left for reconciliation to delete.
     *
     * @return bool `true` when this process holds the lease; `false` when its file could not be created or locked.
     */
    public function acquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }

        $file = $this->directory . DIRECTORY_SEPARATOR . time() . '-' . bin2hex(random_bytes(8)) . self::EXTENSION;

        $handle = @fopen($file, 'x');

        if ($handle === false) {
            return false;
        }

        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return false;
        }

        $this->file = $file;
        $this->handle = $handle;

        return true;
    }

    /**
     * Returns the latest modification time at which an unreferenced `.eml` file may be deleted.
     *
     * The cutoff moves back to one second before the oldest lease a running process holds started, because a file
     * stored since then may belong to a capture still in progress. The leases of processes that ended are deleted once
     * they started at or before the cutoff passed in.
     *
     * @param int $cutoff Unix time at or before which an unreferenced file is old enough to be deleted.
     *
     * @return int Unix time at or before which an unreferenced file may be deleted.
     */
    public function cutoff(int $cutoff): int
    {
        $paths = glob($this->directory . DIRECTORY_SEPARATOR . '*' . self::EXTENSION);

        if ($paths === false) {
            // Without the lease list no file can safely be reclaimed.
            return PHP_INT_MIN;
        }

        $reclaimable = $cutoff;

        foreach ($paths as $path) {
            $start = (int) basename($path);

            if (self::isProtected($path)) {
                $reclaimable = min($reclaimable, $start - 1);
            } elseif ($start <= $cutoff) {
                @unlink($path);
            }
        }

        return $reclaimable;
    }

    /**
     * Ends the lease once the capture holding the files was written or abandoned.
     */
    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }

        fclose($this->handle);

        $this->handle = null;

        @unlink($this->file);
    }

    /**
     * Checks whether a lease may still protect files, including when its lock cannot be inspected.
     *
     * @param string $path Path of the lease file.
     *
     * @return bool `false` only when a shared lock confirms that the lease is no longer held.
     */
    private static function isProtected(string $path): bool
    {
        $handle = @fopen($path, 'r');

        if ($handle === false) {
            return true;
        }

        try {
            return !flock($handle, LOCK_SH | LOCK_NB);
        } finally {
            fclose($handle);
        }
    }
}
