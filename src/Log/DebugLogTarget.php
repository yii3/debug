<?php

declare(strict_types=1);

namespace Yii3\Debug\Log;

use Yiisoft\Log\{Message, Target};

use function array_values;

/**
 * Accumulates Yiisoft log messages in memory for the current request.
 *
 * A capture-only target retains messages only between {@see startCapture()} and {@see stopCapture()}, so a process
 * that never captures, such as a worker running a skipped command, keeps none of them. Any other target retains every
 * message until it is reset.
 */
final class DebugLogTarget extends Target
{
    /**
     * Stores the log messages accumulated for the current request.
     *
     * @var list<Message>
     */
    private array $captured = [];
    /**
     * Whether a capture is collecting the messages.
     */
    private bool $capturing = false;

    /**
     * Sets the export interval to `1`, so every logged message reaches the capture as soon as it is collected.
     *
     * @param bool $captureOnly Whether messages are retained only while a capture is collecting; `false` retains every
     * message.
     */
    public function __construct(private readonly bool $captureOnly = false)
    {
        parent::__construct();

        $this->setExportInterval(1);
    }

    /**
     * Returns the messages accumulated for the current request.
     *
     * @return list<Message> Messages accumulated in emission order.
     */
    public function messages(): array
    {
        return $this->captured;
    }

    /**
     * Clears all messages accumulated for the previous request.
     */
    public function reset(): void
    {
        $this->collect([], true);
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

    /**
     * Accumulates the flushed messages, so the capture keeps every message of the request.
     *
     * A capture-only target drops the flushed messages while no capture is collecting.
     */
    protected function export(): void
    {
        if ($this->captureOnly && $this->capturing === false) {
            return;
        }

        $this->captured = [
            ...$this->captured,
            ...array_values($this->getMessages()),
        ];
    }
}
