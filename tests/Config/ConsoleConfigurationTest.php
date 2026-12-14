<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Config;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Panel\Console\ConsoleSnapshot;
use PHPForge\Debug\Storage\SnapshotStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleErrorEvent, ConsoleTerminateEvent};
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Collector\{ConsoleCollector, DumpCollector, MailCollector};
use Yii3\Debug\Console\{CommandInvocation, ConsoleCapture};
use Yii3\Debug\Tests\Support\{ConsoleApplicationFactory, PackageConfiguration, TemporaryDirectory};
use Yii3\Debug\Tests\Support\Stubs\Console\ExitCodeCommandStub;
use Yii3\Debug\Tests\Support\Stubs\SymfonyEventDispatcherStub;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Di\Container;
use Yiisoft\EventDispatcher\Dispatcher\Dispatcher;
use Yiisoft\EventDispatcher\Provider\{ListenerCollection, Provider};
use Yiisoft\Mailer\Event\AfterSend;

use function array_keys;
use function array_values;
use function is_array;
use function is_callable;
use function is_string;

/**
 * Integration tests for the packaged `config/di-console.php` and `config/events-console.php` groups capturing a console
 * command through the container.
 */
#[Group('console')]
final class ConsoleConfigurationTest extends TestCase
{
    private string $root = '';

    public function testApplicationCapturePolicyReachesTheContainerConsoleCollector(): void
    {
        $collector = PackageConfiguration::container(
            definitions: [
                CapturePolicy::class => new CapturePolicy(['pin']),
            ],
        )->get(ConsoleCollector::class);

        self::assertInstanceOf(
            ConsoleCollector::class,
            $collector,
            'Container must build the Console collector.',
        );

        $collector->startup();
        $collector->collectCommand(
            new CommandInvocation('app:exit', 'yii app:exit', ExitCodeCommandStub::class, [], [], ''),
        );
        $collector->collectError(new RuntimeException('Exit failed: pin=1234, password=kept'));

        self::assertSame(
            'Exit failed: pin=[redacted], password=[redacted]',
            ConsoleSnapshot::fromArray($collector->capture())->exception?->getMessage(),
            'Application policy and default keys must be redacted.',
        );
    }

    public function testConsoleEventsRouteTheSymfonyEventsToTheCapture(): void
    {
        self::assertSame(
            [
                ConsoleCommandEvent::class => [
                    [
                        ConsoleCapture::class,
                        'onCommand',
                    ],
                ],
                ConsoleErrorEvent::class => [
                    [
                        ConsoleCapture::class,
                        'onError',
                    ],
                ],
                ConsoleTerminateEvent::class => [
                    [
                        ConsoleCapture::class,
                        'onTerminate',
                    ],
                ],
                AfterSend::class => [
                    [
                        MailCollector::class,
                        'collect',
                    ],
                ],
            ],
            PackageConfiguration::consoleEvents(PackageConfiguration::params(self::enabled())),
            'Every console event must reach the capture, and sent mail its collector.',
        );
    }

    public function testConsoleGroupsStayEmptyUntilEnabled(): void
    {
        $params = PackageConfiguration::params();

        self::assertSame(
            [],
            PackageConfiguration::consoleDefinitions($params),
            'Console definitions must be opt-in.',
        );
        self::assertSame(
            [],
            PackageConfiguration::consoleEvents($params),
            'Console listeners must be opt-in.',
        );
    }

    public function testConsoleGroupsStayEmptyWithoutThePackageParams(): void
    {
        self::assertSame(
            [],
            PackageConfiguration::consoleDefinitions([]),
            'Console definitions must tolerate an aggregate without the package params.',
        );
        self::assertSame(
            [],
            PackageConfiguration::consoleEvents([]),
            'Console events must tolerate an aggregate without the package params.',
        );
    }

    public function testContainerCapturesACommandWithTheConsoleCollectors(): void
    {
        $container = $this->container(self::enabled());

        $this->runCommand($container, 'app:exit');

        $store = $container->get(SnapshotStore::class);

        self::assertInstanceOf(
            SnapshotStore::class,
            $store,
            'Store must be packaged.',
        );

        $summary = array_values($store->loadManifest())[0] ?? null;

        self::assertSame(
            ['CONSOLE', 3],
            [$summary?->method, $summary?->statusCode],
            'Command must be captured with its exit code.',
        );
        self::assertSame(
            ['log', 'event', 'profiling', 'db', 'console', 'mail', 'dump'],
            array_keys($store->readSnapshot($summary->tag ?? '')->panels ?? []),
            'Console capture must leave out the Request, User, and Asset collectors.',
        );
    }

    public function testDisabledCollectorIsLeftOutOfTheConsoleCapture(): void
    {
        $container = $this->container(
            [
                ...self::enabled(),
                'collectors' => [
                    'dump' => [
                        'class' => DumpCollector::class,
                        'enabled' => false,
                    ],
                ],
            ],
        );

        $this->runCommand($container, 'app:exit');

        $store = $container->get(SnapshotStore::class);

        self::assertInstanceOf(
            SnapshotStore::class,
            $store,
            'Store must be packaged.',
        );

        $tag = array_keys($store->loadManifest())[0] ?? '';

        self::assertSame(
            ['log', 'event', 'profiling', 'db', 'console', 'mail'],
            array_keys($store->readSnapshot($tag)->panels ?? []),
            'A disabled collector must not be captured.',
        );
    }

    public function testSkipPatternsComeFromTheParameters(): void
    {
        $container = $this->container(
            [
                'console' => [
                    'enabled' => true,
                    'skipCommands' => ['app:*'],
                ],
            ],
        );

        $this->runCommand($container, 'app:exit');

        $store = $container->get(SnapshotStore::class);

        self::assertInstanceOf(
            SnapshotStore::class,
            $store,
            'Store must be packaged.',
        );
        self::assertSame(
            [],
            $store->loadManifest(),
            'A configured pattern must skip the command.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-console-config-');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    /**
     * Builds a container from the packaged collector, storage, toolbar, and console definitions.
     *
     * @param array<string, mixed> $debug Entries merged into `params['yii3/debug']`.
     */
    private function container(array $debug): Container
    {
        $params = PackageConfiguration::params($debug);

        return PackageConfiguration::container(
            $debug,
            [
                ...PackageConfiguration::serviceDefinitions('collectors', $params),
                ...PackageConfiguration::serviceDefinitions('storage', $params),
                ...PackageConfiguration::serviceDefinitions('toolbar', $params),
                ...PackageConfiguration::consoleDefinitions($params),
                Aliases::class => new Aliases(['@runtime' => $this->root]),
                DeferredCapture::class => new DeferredCapture(static function (callable $shutdown): void {}),
            ],
        );
    }

    /**
     * @return array<string, mixed> `yii3/debug` entries enabling the console capture.
     */
    private static function enabled(): array
    {
        return [
            'console' => [
                'enabled' => true,
                'skipCommands' => ConsoleCapture::DEFAULT_SKIP_COMMANDS,
            ],
        ];
    }

    /**
     * Runs a command with the packaged console listeners resolved from the container, then ends the application.
     */
    private function runCommand(Container $container, string $name): void
    {
        $listeners = new ListenerCollection();

        foreach (
            PackageConfiguration::consoleEvents(PackageConfiguration::params(self::enabled())) as $event => $entries
        ) {
            foreach (is_array($entries) ? $entries : [] as $entry) {
                $service = is_array($entry) && is_string($entry[0] ?? null) ? $container->get($entry[0]) : null;
                $listener = [$service, is_array($entry) ? $entry[1] ?? '' : ''];

                if (is_callable($listener)) {
                    $listeners = $listeners->add($listener, $event);
                }
            }
        }

        $application = ConsoleApplicationFactory::create([], [new ExitCodeCommandStub()]);

        $application->setDispatcher(new SymfonyEventDispatcherStub(new Dispatcher(new Provider($listeners))));

        $input = ConsoleApplicationFactory::input($name);

        $application->run($input, new BufferedOutput());

        $deferredCapture = $container->get(DeferredCapture::class);

        self::assertInstanceOf(
            DeferredCapture::class,
            $deferredCapture,
            'Deferred capture must be shared.',
        );

        $deferredCapture->finalize();
    }
}
