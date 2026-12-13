<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs;

use PHPForge\Debug\CollectorInterface;

/**
 * Captures a fixed payload under the given ID, such as a replacement collector writing its own schema.
 */
final class PayloadCollectorStub implements CollectorInterface
{
    /**
     * @param string $id Stable collector ID.
     * @param array<string, mixed> $payload Payload returned by every capture.
     */
    public function __construct(private readonly string $id, private readonly array $payload) {}

    /**
     * @return array<string, mixed>
     */
    public function capture(): array
    {
        return $this->payload;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function shutdown(): void {}

    public function startup(): void {}
}
