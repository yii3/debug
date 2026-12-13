<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs;

use PHPForge\Debug\CollectorInterface;
use RuntimeException;

/**
 * Fails its first startup and starts normally afterwards.
 */
final class FailingStartupCollectorStub implements CollectorInterface
{
    /**
     * Message of the startup failure.
     */
    public const string MESSAGE = 'Collector startup failed.';

    private bool $failed = false;

    public function capture(): array|null
    {
        return null;
    }

    public function id(): string
    {
        return 'failing-startup';
    }

    public function shutdown(): void {}

    public function startup(): void
    {
        if ($this->failed === false) {
            $this->failed = true;

            throw new RuntimeException(
                self::MESSAGE,
            );
        }
    }
}
