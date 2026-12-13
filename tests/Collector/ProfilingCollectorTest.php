<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Collector;

use PHPUnit\Framework\Attributes\{Group, IgnoreDeprecations};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Yii3\Debug\Collector\ProfilingCollector;
use Yii3\Debug\Profiling\DebugProfilerTarget;
use Yii3\Debug\Tests\Support\{Captured, HelperFactory};
use Yiisoft\Profiler\Profiler;

use function array_key_exists;
use function microtime;

/**
 * Unit tests for {@see ProfilingCollector} request metrics, profiler blocks, and reusable-worker lifecycle.
 */
#[Group('collector')]
#[Group('profile')]
#[IgnoreDeprecations('Yiisoft\\\\Profiler\\\\Message::context\\(\\)')]
final class ProfilingCollectorTest extends TestCase
{
    public function testCaptureIgnoresATargetMessageTheProfilerStillHolds(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger());
        $collector = new ProfilingCollector($profiler, $target);

        $collector->startup();
        $profiler->begin('shared');
        $profiler->end('shared');
        $target->collect($profiler->getMessages());

        $snapshot = Captured::profiling($collector);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );

        $entries = $snapshot->entries();

        self::assertCount(
            1,
            $entries,
            'A span held by both sources must be counted once.',
        );
        self::assertSame(
            'shared',
            $entries[0]->info,
            'The surviving row must be the shared span.',
        );
    }

    public function testCaptureMergesFlushedTargetMessagesWithUnflushedProfilerMessages(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger(), [$target]);
        $collector = new ProfilingCollector($profiler, $target);

        $collector->startup();
        $profiler->begin('flushed');
        $profiler->end('flushed');
        $profiler->flush();
        $profiler->begin('pending');
        $profiler->end('pending');

        $snapshot = Captured::profiling($collector);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );

        $entries = $snapshot->entries();

        self::assertCount(
            2,
            $entries,
            'A flush performed mid-request must not drop its spans.',
        );
        self::assertSame(
            ['flushed', 'pending'],
            [$entries[0]->info, $entries[1]->info],
            'Order: begin timestamp.',
        );
    }

    public function testCaptureNormalizesNestedYiiProfilerMessages(): void
    {
        $profiler = new Profiler(new NullLogger());
        $collector = new ProfilingCollector($profiler);

        $collector->startup();
        $profiler->begin('service', ['category' => 'App\\Service::run']);
        $profiler->begin('SELECT 1', ['category' => 'Yiisoft\\Db\\Command::query']);
        $profiler->end('SELECT 1', ['category' => 'Yiisoft\\Db\\Command::query']);
        $profiler->end('service', ['category' => 'App\\Service::run']);

        $snapshot = Captured::profiling($collector);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );

        $entries = $snapshot->entries();

        self::assertCount(
            2,
            $entries,
            'Both completed profiler blocks must be captured.',
        );
        self::assertSame(
            'App\\Service::run',
            $entries[0]->category,
            'The outer profiler category must be preserved.',
        );
        self::assertSame(
            0,
            $entries[0]->level,
            'The outer block must retain its top-level depth.',
        );
        self::assertSame(
            'SELECT 1',
            $entries[1]->info,
            'The nested profiler token must become the shared info field.',
        );
        self::assertSame(
            1,
            $entries[1]->level,
            'The nested block must preserve its explicit profiler depth.',
        );
        self::assertCount(
            4,
            $snapshot->samples(),
            'Every captured block must contribute begin and end memory samples.',
        );
    }

    public function testCaptureRetainsMessagesCompletedAfterProfilerFlush(): void
    {
        $profiler = new Profiler(new NullLogger());

        $profiler->begin('previous');
        $profiler->end('previous');

        $collector = new ProfilingCollector($profiler);

        $collector->startup();
        $profiler->flush();
        $profiler->begin('current-first');
        $profiler->end('current-first');
        $profiler->begin('current-second');
        $profiler->end('current-second');

        $snapshot = Captured::profiling($collector);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'The active lifecycle must expose a snapshot after the profiler is flushed.',
        );

        $entries = $snapshot->entries();

        self::assertCount(
            2,
            $entries,
            'A stale pre-flush offset must not skip current profiler blocks.',
        );
        self::assertSame(
            'current-first',
            $entries[0]->info,
            'The first block completed after the flush must be retained.',
        );
        self::assertSame(
            'current-second',
            $entries[1]->info,
            'The second block completed after the flush must be retained.',
        );
    }

    public function testCaptureReturnsMetricsDuringActiveLifecycle(): void
    {
        $collector = new ProfilingCollector(new Profiler(new NullLogger()));

        self::assertSame(
            'profiling',
            $collector->id(),
            'The collector ID must match the Profiling panel payload key.',
        );
        self::assertNull(
            Captured::profiling($collector),
            'An inactive collector must not produce a snapshot.',
        );

        $collector->startup();
        $snapshot = Captured::profiling($collector);

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );
        self::assertGreaterThanOrEqual(
            0.0,
            $snapshot->time,
            'Elapsed time must not be negative.',
        );
        self::assertGreaterThan(
            0,
            $snapshot->memory,
            'Peak memory must be positive.',
        );
        self::assertSame(
            [],
            $snapshot->entries(),
            'A profiler with no completed blocks must keep the table empty.',
        );
        self::assertSame(
            [],
            $snapshot->samples(),
            'A profiler with no completed blocks must keep samples empty.',
        );

        $collector->shutdown();

        self::assertNull(
            Captured::profiling($collector),
            'Shutdown must make the collector inactive.',
        );
    }

    public function testCollectRequestAnchorsOnCurrentRequestTimeFloat(): void
    {
        $hadRequestTime = array_key_exists('REQUEST_TIME_FLOAT', $_SERVER);

        $requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;

        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 3_600.0;

        try {
            $collector = new ProfilingCollector();

            $requestStart = microtime(true) - 5.0;

            $collector->startup();
            $collector->collectRequest(
                HelperFactory::createRequest(
                    serverParams: ['REQUEST_TIME_FLOAT' => $requestStart],
                ),
            );

            $before = microtime(true);
            $snapshot = Captured::profiling($collector);
            $after = microtime(true);

            $collector->shutdown();
        } finally {
            if ($hadRequestTime) {
                $_SERVER['REQUEST_TIME_FLOAT'] = $requestTime;
            } else {
                unset($_SERVER['REQUEST_TIME_FLOAT']);
            }
        }

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );
        self::assertGreaterThanOrEqual(
            $before - $requestStart,
            $snapshot->time,
            'Timing must anchor on the current PSR-7 request start timestamp.',
        );
        self::assertLessThanOrEqual(
            $after - $requestStart,
            $snapshot->time,
            'Timing must ignore a stale worker-global request timestamp.',
        );
    }

    public function testCollectRequestFallsBackWhenRequestTimeFloatIsUnavailable(): void
    {
        $hadRequestTime = array_key_exists('REQUEST_TIME_FLOAT', $_SERVER);

        $requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;

        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 3_600.0;

        try {
            $collector = new ProfilingCollector();

            $collector->startup();

            $before = microtime(true);
            $collector->collectRequest(HelperFactory::createRequest());
            $snapshot = Captured::profiling($collector);
            $after = microtime(true);

            $collector->shutdown();
        } finally {
            if ($hadRequestTime) {
                $_SERVER['REQUEST_TIME_FLOAT'] = $requestTime;
            } else {
                unset($_SERVER['REQUEST_TIME_FLOAT']);
            }
        }

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );
        self::assertGreaterThanOrEqual(
            0.0,
            $snapshot->time,
            'Fallback timing must not be negative.',
        );
        self::assertLessThanOrEqual(
            $after - $before,
            $snapshot->time,
            'Fallback timing must use the current time rather than worker-global state.',
        );
    }

    public function testCollectRequestStartUsesResolvedMiddlewareTimestamp(): void
    {
        $collector = new ProfilingCollector();

        $requestStart = microtime(true) - 5.0;

        $collector->startup();
        $collector->collectRequestStart($requestStart);

        $before = microtime(true);

        $snapshot = Captured::profiling($collector);

        $after = microtime(true);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );
        self::assertGreaterThanOrEqual(
            $before - $requestStart,
            $snapshot->time,
            'The middleware-resolved request timestamp must become the profiling origin.',
        );
        self::assertLessThanOrEqual(
            $after - $requestStart,
            $snapshot->time,
            'The resolved timestamp must remain scoped to the current request.',
        );
    }

    public function testNewLifecycleSkipsMessagesCompletedBeforeStartup(): void
    {
        $profiler = new Profiler(new NullLogger());

        $profiler->begin('previous');
        $profiler->end('previous');

        $collector = new ProfilingCollector($profiler);

        $collector->startup();
        $profiler->begin('current');
        $profiler->end('current');

        $snapshot = Captured::profiling($collector);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'The active lifecycle must expose a snapshot.',
        );

        $entries = $snapshot->entries();

        self::assertCount(
            1,
            $entries,
            'Only the current lifecycle block must be captured.',
        );
        self::assertSame(
            'current',
            $entries[0]->info,
            'Messages completed before startup must be excluded.',
        );
    }

    public function testShutdownClearsTheTargetForTheNextRequest(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger(), [$target]);
        $collector = new ProfilingCollector($profiler, $target);

        $collector->startup();
        $profiler->begin('current');
        $profiler->end('current');
        $profiler->flush();
        $collector->shutdown();

        self::assertSame(
            [],
            $target->messages(),
            'Spans of the finished request must not leak into the next one.',
        );
    }

    public function testStartupAnchorsOnRequestTimeFloatForDirectLifecycleCallers(): void
    {
        $hadRequestTime = array_key_exists('REQUEST_TIME_FLOAT', $_SERVER);

        $requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;

        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 5.0;

        try {
            $collector = new ProfilingCollector();

            $collector->startup();

            $snapshot = Captured::profiling($collector);

            $collector->shutdown();
        } finally {
            if ($hadRequestTime) {
                $_SERVER['REQUEST_TIME_FLOAT'] = $requestTime;
            } else {
                unset($_SERVER['REQUEST_TIME_FLOAT']);
            }
        }

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );
        self::assertGreaterThan(
            4.0,
            $snapshot->time,
            'Direct lifecycle callers must retain the SAPI request-start fallback.',
        );
    }

    public function testStartupDropsTheSpansTheTargetKeptFromThePreviousRequest(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger(), [$target]);

        $profiler->begin('previous');
        $profiler->end('previous');
        $profiler->flush();

        $collector = new ProfilingCollector($profiler, $target);

        $collector->startup();
        $profiler->begin('current');
        $profiler->end('current');
        $profiler->flush();

        $snapshot = Captured::profiling($collector);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot.',
        );

        $entries = $snapshot->entries();

        self::assertCount(
            1,
            $entries,
            'Spans of an earlier request must not reappear.',
        );
        self::assertSame(
            'current',
            $entries[0]->info,
            'Only the span of the active lifecycle may remain.',
        );
    }

    public function testStartupRemainsIdempotentWithoutAdvancingMessageCursor(): void
    {
        $profiler = new Profiler(new NullLogger());
        $collector = new ProfilingCollector($profiler);

        $collector->startup();

        $profiler->begin('current');
        $profiler->end('current');

        $collector->startup();

        $snapshot = Captured::profiling($collector);

        $collector->shutdown();

        self::assertNotNull(
            $snapshot,
            'An active collector must expose a snapshot after repeated startup calls.',
        );
        self::assertSame(
            'current',
            $snapshot->entries()[0]->info ?? null,
            'Repeated startup calls must not move the cursor past messages captured in the active lifecycle.',
        );
    }
}
