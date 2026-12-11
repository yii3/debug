<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs;

use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Hands the events of a Symfony console application to a PSR-14 dispatcher, ignoring the event name, as the Yii
 * console application does.
 */
final readonly class SymfonyEventDispatcherStub implements EventDispatcherInterface
{
    public function __construct(private PsrEventDispatcherInterface $dispatcher) {}

    public function dispatch(object $event, string|null $eventName = null): object
    {
        $this->dispatcher->dispatch($event);

        return $event;
    }
}
