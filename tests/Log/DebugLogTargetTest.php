<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Log;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Yii3\Debug\Log\DebugLogTarget;
use Yiisoft\Log\Message;

use function array_chunk;
use function array_map;

/**
 * Unit tests for {@see DebugLogTarget} accumulating Yiisoft log messages, standalone and only while a capture collects.
 */
#[Group('log')]
#[Group('log-target')]
final class DebugLogTargetTest extends TestCase
{
    public function testCaptureOnlyTargetRetainsMessagesOnlyWhileACaptureCollects(): void
    {
        $target = new DebugLogTarget(captureOnly: true);

        self::collectBatches($target, 'idle', 4096, 64);

        self::assertSame(
            [],
            $target->messages(),
            'No message may be retained before a capture starts.',
        );

        $target->startCapture();

        self::collectBatches($target, 'captured', 4096, 64);

        self::assertSame(
            self::texts('captured', 4096),
            self::messageTexts($target),
            'Every message of the capture must be retained in order.',
        );

        $target->stopCapture();

        self::assertSame(
            [],
            $target->messages(),
            'Stopping must discard the messages of the capture.',
        );

        self::collectBatches($target, 'after', 4096, 64);

        self::assertSame(
            [],
            $target->messages(),
            'No message may be retained after the capture stopped.',
        );
    }

    public function testCaptureSwitchesKeepAStandaloneTargetRetaining(): void
    {
        $target = new DebugLogTarget();

        $target->collect([self::message('standalone')], false);

        self::assertSame(
            ['standalone'],
            self::messageTexts($target),
            'A standalone target must retain without a capture.',
        );

        $target->startCapture();

        self::assertSame(
            [],
            $target->messages(),
            'Starting must discard the messages retained before.',
        );

        $target->collect([self::message('captured')], false);
        $target->stopCapture();

        self::assertSame(
            [],
            $target->messages(),
            'Stopping must discard the messages of the capture.',
        );

        $target->collect([self::message('after')], false);

        self::assertSame(
            ['after'],
            self::messageTexts($target),
            'A standalone target must keep retaining after a capture.',
        );
    }

    public function testCollectExportsEveryBatchAndPreservesEmissionOrder(): void
    {
        $target = new DebugLogTarget();

        $first = self::message('first');
        $second = self::message('second');

        $target->collect(['first' => $first], false);

        self::assertSame(
            [$first],
            $target->messages(),
            'A non-final batch must be exported immediately for request capture.',
        );

        $target->collect(['second' => $second], false);

        self::assertSame(
            [$first, $second],
            $target->messages(),
            'Subsequent batches must append by value in emission order.',
        );
    }

    public function testLongOrderedListSurvivesVariedFlushSizesAndReset(): void
    {
        $target = new DebugLogTarget();

        $expected = [];
        $sequence = 0;

        foreach ([1, 2, 3, 7, 64, 100, 101, 500] as $size) {
            $batch = [];

            for ($index = 0; $index < $size; $index++) {
                $text = 'row-' . $sequence++;
                $batch[] = self::message($text);
                $expected[] = $text;
            }

            $target->collect($batch, $size % 2 === 0);
        }

        self::assertSame(
            $expected,
            self::messageTexts($target),
            'Every message must be retained in emission order.',
        );

        $target->reset();
        $target->setExportInterval(7);

        self::collectBatches($target, 'next', 250, 3);

        $target->collect([], true);

        self::assertSame(
            self::texts('next', 250),
            self::messageTexts($target),
            'After a reset, every new message must be retained in order.',
        );
    }

    public function testResetClearsAccumulatedMessages(): void
    {
        $target = new DebugLogTarget();

        $target->collect([self::message('previous request')], false);
        $target->reset();

        self::assertSame(
            [],
            $target->messages(),
            'Reset must isolate the next request from previously accumulated messages.',
        );
    }

    public function testResetClearsMessagesStillBufferedByTheParentTarget(): void
    {
        $target = new DebugLogTarget();

        $target->setExportInterval(10);
        $target->collect([self::message('previous request')], false);
        $target->reset();
        $target->collect([self::message('current request')], true);

        self::assertSame(
            ['current request'],
            array_map(static fn(Message $message): string => $message->message(), $target->messages()),
            'Reset must clear both exported messages and messages buffered by the parent target.',
        );
    }

    /**
     * Collects `$count` messages named `{$prefix}-{index}` in batches of `$size`, never as a final flush.
     *
     * @param positive-int $size Messages per batch.
     */
    private static function collectBatches(DebugLogTarget $target, string $prefix, int $count, int $size): void
    {
        foreach (array_chunk(self::texts($prefix, $count), $size) as $texts) {
            $target->collect(array_map(self::message(...), $texts), false);
        }
    }

    private static function message(string $message): Message
    {
        return new Message(
            LogLevel::INFO,
            $message,
            [
                'category' => 'test',
                'memory' => 128,
                'time' => 1.0,
                'trace' => [],
            ],
        );
    }

    /**
     * @return list<string> Texts of the messages retained by the target, in emission order.
     */
    private static function messageTexts(DebugLogTarget $target): array
    {
        return array_map(static fn(Message $message): string => $message->message(), $target->messages());
    }

    /**
     * @return list<string> Texts `{$prefix}-0` to `{$prefix}-{$count - 1}`.
     */
    private static function texts(string $prefix, int $count): array
    {
        $texts = [];

        for ($index = 0; $index < $count; $index++) {
            $texts[] = "{$prefix}-{$index}";
        }

        return $texts;
    }
}
