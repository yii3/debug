<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support;

use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\{ArgvInput, InputInterface};
use Symfony\Component\Console\Output\BufferedOutput;
use Yii3\Debug\Tests\Support\Stubs\SymfonyEventDispatcherStub;
use Yiisoft\EventDispatcher\Dispatcher\Dispatcher;
use Yiisoft\EventDispatcher\Provider\{ListenerCollection, Provider};

use function array_values;

/**
 * Creates Symfony console applications whose events reach PSR-14 listeners, as in a Yii console application.
 */
final class ConsoleApplicationFactory
{
    /**
     * Returns the event the application dispatches before running a command, without running it.
     *
     * The input is bound to the command definition merged with the application definition, as Symfony binds it.
     *
     * @param Command $command Command the event describes.
     * @param InputInterface $input Process arguments naming the command.
     *
     * @throws RuntimeException when the application never dispatched the event.
     */
    public static function commandEvent(Command $command, InputInterface $input): ConsoleCommandEvent
    {
        $events = [];

        self::create(
            [
                ConsoleCommandEvent::class => [
                    static function (ConsoleCommandEvent $event) use (&$events): void {
                        $event->disableCommand();

                        $events[] = $event;
                    },
                ],
            ],
            [$command],
        )->run($input, new BufferedOutput());

        return $events[0] ?? throw new RuntimeException('The command event was not dispatched.');
    }

    /**
     * Builds a console application that never exits the process.
     *
     * @param array<string, list<callable(never): void>> $listeners Listeners keyed by the event class they receive.
     * @param list<Command> $commands Commands the application registers.
     */
    public static function create(array $listeners, array $commands): Application
    {
        $collection = new ListenerCollection();

        foreach ($listeners as $event => $eventListeners) {
            foreach ($eventListeners as $listener) {
                $collection = $collection->add($listener, $event);
            }
        }

        $application = new Application();

        $application->setAutoExit(false);
        $application->setDispatcher(new SymfonyEventDispatcherStub(new Dispatcher(new Provider($collection))));
        $application->addCommands($commands);

        return $application;
    }

    /**
     * Builds non-interactive process arguments, so an unknown command never prompts for an alternative.
     *
     * @param string ...$arguments Arguments after the entry script.
     */
    public static function input(string ...$arguments): ArgvInput
    {
        $input = new ArgvInput(
            [
                'yii',
                ...array_values($arguments),
            ],
        );

        $input->setInteractive(false);

        return $input;
    }
}
