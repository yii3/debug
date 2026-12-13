<?php

declare(strict_types=1);

namespace Yii3\Debug\Profiling;

use Yiisoft\Profiler\Message;
use Yiisoft\Profiler\Target\AbstractTarget;

/**
 * Accumulates the profiler messages dispatched to targets in memory for the current request.
 *
 * `Yiisoft\Profiler\Profiler::flush()` moves its messages out before dispatching them, so a flush performed while the
 * capture is still deferred would otherwise leave the Profiling panel empty.
 *
 * A capture-only target retains messages only between {@see startCapture()} and {@see stopCapture()}, so a process
 * that never captures keeps none of them. Any other target retains every message until it is reset.
 */
final class DebugProfilerTarget extends AbstractTarget
{
    /**
     * @var list<Message> Messages exported since the last reset.
     */
    private array $captured = [];
    /**
     * Whether a capture is collecting the messages.
     */
    private bool $capturing = false;

    /**
     * Creates the target.
     *
     * @param bool $captureOnly Whether messages are retained only while a capture is collecting; `false` retains every
     * message.
     */
    public function __construct(private readonly bool $captureOnly = false) {}

    /**
     * Accumulates the exported messages, so every flush of the request reaches the capture.
     *
     * A capture-only target drops the exported messages while no capture is collecting.
     *
     * @param Message[] $messages Profiling messages exported by the profiler.
     */
    public function export(array $messages): void
    {
        if ($this->captureOnly && $this->capturing === false) {
            return;
        }

        foreach ($messages as $message) {
            $this->captured[] = $message;
        }
    }

    /**
     * Returns the messages accumulated for the current request.
     *
     * @return list<Message> Messages accumulated in export order.
     */
    public function messages(): array
    {
        return $this->captured;
    }

    /**
     * Clears the messages accumulated for the previous request.
     */
    public function reset(): void
    {
        $this->captured = [];
    }

    /**
     * Starts retaining the messages of a capture, discarding the messages accumulated before it.
     */
    public function startCapture(): void
    {
        $this->reset();

        $this->capturing = true;
    }

    /**
     * Ends the capture, discarding its messages; a capture-only target retains nothing until the next capture starts.
     */
    public function stopCapture(): void
    {
        $this->reset();

        $this->capturing = false;
    }
}
