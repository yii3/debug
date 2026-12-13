<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs\Console;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Event\ConsoleErrorEvent;

use function sprintf;

/**
 * Logs a console error the way the `yiisoft/yii-console` error listener does, with the exception message in the text.
 */
final readonly class ErrorLoggingListenerStub
{
    /**
     * @param LoggerInterface $logger Logger receiving the error.
     * @param array<string, mixed> $context Extra PSR-3 context logged with the exception.
     */
    public function __construct(private LoggerInterface $logger, private array $context = []) {}

    public function __invoke(ConsoleErrorEvent $event): void
    {
        $exception = $event->getError();

        $this->logger->error(
            sprintf(
                '%s: %s in %s:%s while running console command "%s".',
                $exception::class,
                $exception->getMessage(),
                $exception->getFile(),
                $exception->getLine(),
                $event->getCommand()?->getName() ?? 'unknown',
            ),
            [
                'exception' => $exception,
                ...$this->context,
            ],
        );
    }
}
