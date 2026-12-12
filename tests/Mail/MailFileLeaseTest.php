<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Mail;

use PHPUnit\Framework\TestCase;
use Xepozz\InternalMocker\MockerState;
use Yii3\Debug\Mail\MailFileLease;
use Yii3\Debug\Tests\Support\TemporaryDirectory;

use function array_column;
use function array_filter;
use function basename;
use function count;
use function file_put_contents;
use function glob;
use function is_resource;
use function mkdir;

use const DIRECTORY_SEPARATOR;
use const PHP_INT_MIN;

/**
 * Unit tests for {@see MailFileLease} marking the `.eml` files of a capture in progress for every process.
 */
final class MailFileLeaseTest extends TestCase
{
    private string $mail = '';
    private string $root = '';

    public function testAcquireFailsWhenTheLeaseFileCannotBeCreated(): void
    {
        self::assertFalse(
            (new MailFileLease("{$this->root}/missing"))->acquire(),
            'A missing directory must yield no lease.',
        );
    }

    public function testAcquireFailsWhenTheLeaseFileCannotBeLocked(): void
    {
        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'flock',
            [],
            false,
            true,
        );

        self::assertFalse(
            (new MailFileLease($this->mail))->acquire(),
            'An unlocked lease must not count as held.',
        );
        self::assertCount(
            1,
            $this->leases(),
            'The unlocked lease file is left for reconciliation.',
        );
        self::assertSame(
            0,
            $this->openHandleCount(),
            'A failed lock must close the newly opened handle.',
        );
    }

    public function testAcquireHoldsOneLockedLeaseNamedAfterItsStart(): void
    {
        $this->startAt(1_700_000_000);

        $lease = new MailFileLease($this->mail);

        self::assertTrue(
            $lease->acquire(),
            'First acquisition must hold the lease.',
        );
        self::assertTrue(
            $lease->acquire(),
            'Held lease must be reported as held.',
        );

        $leases = $this->leases();

        self::assertCount(
            1,
            $leases,
            'A held lease must not be taken twice.',
        );
        self::assertMatchesRegularExpression(
            '/^1700000000-[0-9a-f]{16}\.lease$/',
            basename($leases[0]),
            'Name must carry the start and a sixteen-digit random suffix.',
        );
        self::assertSame(
            1_699_999_999,
            (new MailFileLease($this->mail))->cutoff(1_800_000_000),
            'Another handle must see the lease locked.',
        );
        self::assertSame(
            1,
            $this->openHandleCount(),
            'Only the owner may keep a handle open after a lock probe.',
        );
    }

    public function testCutoffDeletesTheLeasesOfEndedProcessesOnceAged(): void
    {
        $this->abandonLeaseStartedAt(1_000);
        $this->abandonLeaseStartedAt(1_001);

        self::assertSame(
            1_000,
            (new MailFileLease($this->mail))->cutoff(1_000),
            'An ended lease must not move the cutoff.',
        );
        self::assertSame(
            0,
            $this->openHandleCount(),
            'Probing an unlocked lease must close its handle before deletion.',
        );

        $leases = $this->leases();

        self::assertCount(
            1,
            $leases,
            'Only the lease started at or before the cutoff must be deleted.',
        );
        self::assertStringStartsWith(
            '1001-',
            basename($leases[0]),
            'The lease started after the cutoff must be kept.',
        );
    }

    public function testCutoffMovesBackBeforeTheOldestRunningLease(): void
    {
        $this->startAt(2_000);

        $newer = new MailFileLease($this->mail);

        $newer->acquire();

        $this->startAt(1_000);

        $older = new MailFileLease($this->mail);

        $older->acquire();

        $observer = new MailFileLease($this->mail);

        self::assertSame(
            999,
            $observer->cutoff(5_000),
            'Cutoff must end one second before the oldest running lease started.',
        );
        self::assertSame(
            500,
            $observer->cutoff(500),
            'An earlier cutoff must be kept.',
        );
        self::assertCount(
            2,
            $this->leases(),
            'Running leases must never be deleted.',
        );
    }

    public function testCutoffProtectsAnUnreadableLeaseUntilItCanBeChecked(): void
    {
        $this->startAt(3_000);

        $lease = new MailFileLease($this->mail);

        $lease->acquire();

        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'fopen',
            [
                $this->leases()[0] ?? '',
                'r',
            ],
            false,
        );

        self::assertSame(
            2_999,
            (new MailFileLease($this->mail))->cutoff(5_000),
            'An unreadable lease must protect files stored since it started.',
        );
        self::assertCount(
            1,
            $this->leases(),
            'An unreadable lease must remain available for a later check.',
        );
    }

    public function testCutoffProtectsEveryFileWhenLeasesCannotBeListed(): void
    {
        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'glob',
            [$this->mail . DIRECTORY_SEPARATOR . '*.lease'],
            false,
        );

        self::assertSame(
            PHP_INT_MIN,
            (new MailFileLease($this->mail))->cutoff(5_000),
            'A failed scan must not be treated as an empty list of leases.',
        );
    }

    public function testCutoffWithoutLeasesKeepsTheCutoff(): void
    {
        self::assertSame(
            1_234,
            (new MailFileLease($this->mail))->cutoff(1_234),
            'Cutoff must be unchanged.',
        );
    }

    public function testReleaseDeletesTheLeaseAndAllowsANewOne(): void
    {
        $lease = new MailFileLease($this->mail);

        $lease->release();
        $lease->acquire();
        $lease->release();

        self::assertSame(
            [],
            $this->leases(),
            'A released lease must be deleted.',
        );
        self::assertSame(
            0,
            $this->openHandleCount(),
            'Releasing the lease must close its handle even when another reference exists.',
        );

        $this->startAt(4_000);

        $lease->acquire();

        self::assertSame(
            3_999,
            (new MailFileLease($this->mail))->cutoff(5_000),
            'A new lease must be held after a release.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-mail-lease-');
        $this->mail = "{$this->root}/mail";

        mkdir($this->mail);
    }

    protected function tearDown(): void
    {
        // Mock traces keep unfinished leases open until the next test, preventing deletion on Windows.
        MockerState::resetState();
        TemporaryDirectory::remove($this->root);
    }

    /**
     * Leaves an unlocked lease file that started at the given time, as a process that died without releasing it does.
     */
    private function abandonLeaseStartedAt(int $start): void
    {
        file_put_contents("{$this->mail}/{$start}-0123456789abcdef.lease", '');
    }

    /**
     * @return list<string>
     */
    private function leases(): array
    {
        $leases = glob("{$this->mail}/*.lease");

        return $leases === false ? [] : $leases;
    }

    /**
     * The mock retains every opened stream, even when the filesystem allows unlinking an open file.
     */
    private function openHandleCount(): int
    {
        $handles = array_column(MockerState::getTraces('Yii3\\Debug\\Mail', 'fopen'), 'result');

        return count(array_filter($handles, is_resource(...)));
    }

    private function startAt(int $time): void
    {
        MockerState::addCondition(
            'Yii3\\Debug\\Mail',
            'time',
            [],
            $time,
        );
    }
}
