<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Profiling;

use PHPUnit\Framework\Attributes\{Group, IgnoreDeprecations};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Yii3\Debug\Profiling\DebugProfilerTarget;
use Yiisoft\Profiler\Message;
use Yiisoft\Profiler\Profiler;

use function array_map;

/**
 * Unit tests for {@see DebugProfilerTarget} in-memory accumulation of the spans the profiler flushes.
 */
#[Group('profile')]
#[IgnoreDeprecations('Yiisoft\\\\Profiler\\\\Message::context\\(\\)')]
final class DebugProfilerTargetTest extends TestCase
{
    public function testCaptureOnlyTargetRetainsSpansOnlyWhileACaptureCollects(): void
    {
        $target = new DebugProfilerTarget(captureOnly: true);
        $profiler = new Profiler(new NullLogger(), [$target]);

        self::profile($profiler, 'idle', 2048);

        self::assertSame(
            [],
            $target->messages(),
            'No span may be retained before a capture starts.',
        );

        $target->startCapture();

        self::profile($profiler, 'captured', 2048);

        self::assertSame(
            self::names('captured', 2048),
            self::tokens($target),
            'Every span of the capture must be retained in order.',
        );

        $target->stopCapture();

        self::assertSame(
            [],
            $target->messages(),
            'Stopping must discard the spans of the capture.',
        );

        self::profile($profiler, 'after', 2048);

        self::assertSame(
            [],
            $target->messages(),
            'No span may be retained after the capture stopped.',
        );
    }

    public function testCaptureSwitchesKeepAStandaloneTargetRetaining(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger(), [$target]);

        self::profile($profiler, 'standalone', 1);

        $target->startCapture();

        self::assertSame(
            [],
            $target->messages(),
            'Starting must discard the spans retained before.',
        );

        self::profile($profiler, 'captured', 1);

        $target->stopCapture();

        self::assertSame(
            [],
            $target->messages(),
            'Stopping must discard the spans of the capture.',
        );

        self::profile($profiler, 'after', 1);

        self::assertSame(
            ['after-0'],
            self::tokens($target),
            'A standalone target must keep retaining after a capture.',
        );
    }

    public function testCollectKeepsOnlyTheCategoriesTheTargetIsInterestedIn(): void
    {
        $profiler = new Profiler(new NullLogger());

        $profiler->begin('kept', ['category' => 'application']);
        $profiler->end('kept', ['category' => 'application']);
        $profiler->begin('dropped', ['category' => 'database']);
        $profiler->end('dropped', ['category' => 'database']);

        $target = (new DebugProfilerTarget())->exclude(['database']);

        $target->collect($profiler->getMessages());

        self::assertSame(
            ['kept'],
            self::tokens($target),
            'Excluded categories must not reach the accumulator.',
        );
    }

    public function testExportAccumulatesEveryFlushOfTheRequest(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger(), [$target]);

        self::assertSame(
            [],
            $target->messages(),
            'A fresh target must hold nothing.',
        );

        $profiler->begin('first');
        $profiler->end('first');
        $profiler->flush();
        $profiler->begin('second');
        $profiler->end('second');
        $profiler->flush();

        self::assertSame(
            ['first', 'second'],
            self::tokens($target),
            'Order: flush order preserved.',
        );
    }

    public function testExportKeepsNothingForAnEmptyFlush(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger(), [$target]);

        $profiler->flush();

        self::assertSame(
            [],
            $target->messages(),
            'A flush with no spans must leave the accumulator empty.',
        );
    }

    public function testResetClearsTheMessagesOfThePreviousRequest(): void
    {
        $target = new DebugProfilerTarget();
        $profiler = new Profiler(new NullLogger(), [$target]);

        $profiler->begin('previous');
        $profiler->end('previous');
        $profiler->flush();

        $target->reset();

        self::assertSame(
            [],
            $target->messages(),
            'Reset must drop every accumulated span.',
        );

        $profiler->begin('current');
        $profiler->end('current');
        $profiler->flush();

        self::assertSame(
            ['current'],
            self::tokens($target),
            'Only the spans of the new request may remain.',
        );
    }

    /**
     * @return list<string> Tokens `{$prefix}-0` to `{$prefix}-{$count - 1}`.
     */
    private static function names(string $prefix, int $count): array
    {
        $names = [];

        for ($index = 0; $index < $count; $index++) {
            $names[] = "{$prefix}-{$index}";
        }

        return $names;
    }

    /**
     * Records `$count` spans named `{$prefix}-{index}` and flushes them to the targets.
     */
    private static function profile(Profiler $profiler, string $prefix, int $count): void
    {
        foreach (self::names($prefix, $count) as $name) {
            $profiler->begin($name);
            $profiler->end($name);
        }

        $profiler->flush();
    }

    /**
     * @return list<string> Tokens of the messages accumulated by the target, in export order.
     */
    private static function tokens(DebugProfilerTarget $target): array
    {
        return array_map(static fn(Message $message): string => $message->token(), $target->messages());
    }
}
