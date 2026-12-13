<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Benchmark;

use Closure;
use HttpSoft\Message\{Response, ServerRequest, StreamFactory};
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Storage\{DebugSnapshot, RequestSummary, SnapshotStore};
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\{LoggerInterface, NullLogger};
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleTerminateEvent};
use Symfony\Component\Console\Input\{ArgvInput, InputOption};
use Symfony\Component\Console\Output\NullOutput;
use Yii3\Debug\Capture\{CaptureWriter, DeferredCapture};
use Yii3\Debug\Collector\{
    AssetCollector,
    ConsoleCollector,
    DbCollector,
    DumpCollector,
    EventCollector,
    LogCollector,
    MailCollector,
    ProfilingCollector,
    RequestCollector,
    UserCollector,
};
use Yii3\Debug\Console\{CommandInvocation, ConsoleCapture};
use Yii3\Debug\Db\{ConnectionInstrumentation, DebugDbProfiler, DebugStatement};
use Yii3\Debug\Event\DebugEventDispatcher;
use Yii3\Debug\Log\DebugLogTarget;
use Yii3\Debug\Mail\{MailFileLease, MailFileStore};
use Yii3\Debug\Middleware\{RequestCaptureMiddleware, ToolbarOptions};
use Yii3\Debug\Profiling\DebugProfilerTarget;
use Yii3\Debug\Tests\Support\DatabaseFixture;
use Yii3\Debug\Tests\Support\Stubs\{ContainerStub, IdentityStub};
use Yii3\Debug\Web\ToolbarRenderer;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\{AssetBundle, AssetLoader, AssetManager, AssetPublisher};
use Yiisoft\Auth\{IdentityInterface, IdentityRepositoryInterface};
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Log\Message;
use Yiisoft\Mailer\Event\AfterSend;
use Yiisoft\Mailer\Message as Letter;
use Yiisoft\NetworkUtilities\IpRanges;
use Yiisoft\Profiler\Message as Span;
use Yiisoft\User\CurrentUser;
use Yiisoft\View\WebView;

use function count;
use function in_array;
use function is_array;
use function sprintf;

final class Corpus
{
    public const array CASES = [
        'web' => 1,
        'webBare' => 100,
        'webPlain' => 50,
        'webJson' => 1,
        'webDenied' => 50,
        'webDebug' => 50,
        'webBusy' => 1,
        'command' => 1,
        'commandMail' => 1,
        'commandSkip' => 150,
        'commandBusy' => 1,
        'worker' => 1,
        'listenerInput' => 10,
        'deferred' => 900,
        'request' => 1,
        'asset' => 60,
        'console' => 25,
        'db' => 10,
        'dump' => 25,
        'event' => 15,
        'log' => 1,
        'mail' => 5,
        'profiling' => 5,
        'user' => 12,
        'dispatch' => 300,
        'dispatchIdle' => 300,
        'dispatchPlain' => 2500,
        'connection' => 150,
        'query' => 10,
        'queryPlain' => 25,
        'logTarget' => 1,
        'profileTarget' => 5,
        'writer' => 2,
        'storage' => 2,
        'lease' => 25,
        'mailFile' => 20,
        'sweep' => 2,
    ];

    private readonly int $count;
    /**
     * @var Closure(): mixed
     */
    private readonly Closure $operation;

    public function __construct(string $path, string $name)
    {
        $this->count = self::CASES[$name] ?? throw new RuntimeException($name);

        $directory = $path . '/case-' . getmypid();

        if (!mkdir($directory, 0o700)) {
            throw new RuntimeException(
                'Cannot isolate fixture.',
            );
        }

        $store = new SnapshotStore($directory . '/store', 0o700, 0o600);
        $files = new MailFileStore($directory);
        $lease = new MailFileLease($directory);
        $options = new ToolbarOptions(historySize: 1);
        $policy = new CapturePolicy();
        $deferred = new DeferredCapture();
        $target = new DebugLogTarget();
        $profiles = new DebugProfilerTarget();
        $message = new Message('info', 'inventory', ['time' => 1000, 'sku' => 7, 'password' => 'fixture']);
        $span = new Span('app', 'inventory', ['beginTime' => 1.0, 'endTime' => 1.5, 'duration' => 0.5]);
        $letter = new AfterSend(new Letter(from: 'a@example.org', to: 'b@example.org', textBody: 'inventory'));
        $bundle = new AssetBundle();
        $event = new stdClass();
        $plain = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        $current = new CurrentUser(
            new class implements IdentityRepositoryInterface {
                public function findIdentity(string $id): IdentityInterface|null
                {
                    return null;
                }
            },
            $plain,
        );

        $current->overrideIdentity(new IdentityStub());

        $user = new UserCollector(new ContainerStub([CurrentUser::class => $current]));
        $log = new LogCollector($target);
        $profiling = new ProfilingCollector(target: $profiles);
        $db = new DbCollector();
        $events = new EventCollector();
        $dispatch = new DebugEventDispatcher($plain, $events);
        $mail = new MailCollector($files);
        $dump = new DumpCollector();
        $asset = new AssetCollector();
        $console = new ConsoleCollector();
        $http = new RequestCollector();
        $shared = [$log, $events, $profiling, $db, $mail, $dump];
        $web = new CollectorCoordinator([$http, ...$shared, $user, $asset]);
        $cli = new CollectorCoordinator([...$shared, $console]);
        $listener = new ConsoleCapture($cli, $store, $options, $deferred);
        $skip = $name === 'commandSkip';
        $command = (new Command($skip ? 'queue:listen' : 'inventory'))
            ->addArgument('sku')
            ->addOption('verbose', 'v')
            ->addOption('password', 'p', InputOption::VALUE_REQUIRED);
        $input = new ArgvInput(['yii', '7', '-vpfixture'], $command->getDefinition());
        $invocation = CommandInvocation::fromInput($command, $input, $policy);
        $output = new NullOutput();
        $start = new ConsoleCommandEvent($command, $input, $output);
        $stop = new ConsoleTerminateEvent($command, $input, $output, 0);
        $request = new ServerRequest(
            ['REMOTE_ADDR' => $name === 'webDenied' ? '192.0.2.1' : '127.0.0.1'],
            parsedBody: ['sku' => 7, 'password' => 'fixture'],
            method: 'POST',
            uri: in_array($name, ['webDebug', 'webBare'], true) ? '/debug' : '/inventory?token=fixture',
            headers: ['Authorization' => 'Bearer fixture'],
        );
        $aliases = new Aliases(
            [
                '@assets' => $directory . '/assets',
                '@assetsUrl' => '/assets',
                '@vendor' => dirname(__DIR__, 2) . '/vendor',
            ],
        );
        $assets = (new AssetManager(
            $aliases,
            new AssetLoader($aliases)
        ))->withPublisher(
            new AssetPublisher($aliases),
        );
        $renderer = new ToolbarRenderer(
            new WebView(),
            $assets,
            $aliases->get('@vendor/php-forge/debug-core/resources/views'),
        );
        $middleware = new RequestCaptureMiddleware(
            $renderer,
            new StreamFactory(),
            $store,
            new IpRanges(['127.0.0.1']),
            $options,
            $policy,
            $web,
            $deferred,
        );
        $response = $name === 'webJson'
            ? new Response(
                headers: ['Content-Type' => 'application/json'],
                body: (new StreamFactory())->createStream('{}'),
            )
            : new Response(
                headers: ['Content-Type' => 'text/html'],
                body: (new StreamFactory())->createStream('<body>inventory</body>'),
            );
        $volume = match ($name) {
            'webBusy', 'commandBusy' => 128,
            'worker', 'logTarget', 'profileTarget' => 512,
            default => 8,
        };

        $logs = [$message];
        $spans = [$span];

        $record = static function () use ($volume, $target, $logs, $profiles, $spans, $dispatch, $event): void {
            for ($i = 0; $i < $volume; $i++) {
                $target->collect($logs, false);
                $profiles->export($spans);
                $dispatch->dispatch($event);
            }
        };
        $idle = new class ($response) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
        $handler = new class ($response, $record) implements RequestHandlerInterface {
            /** @param Closure(): void $record */
            public function __construct(private ResponseInterface $response, private Closure $record) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->record)();

                return $this->response;
            }
        };
        $connection = DatabaseFixture::connection();
        $connection->open();
        $container = new ContainerStub(
            [
                ConnectionInterface::class => $connection,
                LoggerInterface::class => new NullLogger(),
                DebugDbProfiler::class => new DebugDbProfiler($db),
            ],
        );
        $summary = RequestSummary::create('abc123')->withRequest('/inventory', 'POST', '127.0.0.1', 1.0, false);
        $snapshot = new DebugSnapshot($summary, [], []);
        $writer = new CaptureWriter($store, $options);

        $done = 0;

        $finish = static function () use (&$done): void {
            $done++;
        };

        if ($name === 'sweep') {
            // The store sweeps only names it generates: a send time and eight hexadecimal digits.
            file_put_contents($directory . '/19700101-000001-00000000.eml', 'expired');
            touch($directory . '/19700101-000001-00000000.eml', 1);

            for ($i = 0; $i < 128; $i++) {
                file_put_contents($directory . sprintf('/20260101-000000-%08x.eml', $i), 'inventory');
            }
        }

        if ($name === 'dispatch') {
            $events->startup();
        }

        if ($name === 'query') {
            ConnectionInstrumentation::apply($container);
            $db->startup();
        }

        $operations = [
            'request' => static function () use ($http, $request, $response): void {
                $http->collectRequest($request);
                $http->collectResponse($response);
            },
            'asset' => static fn() => $asset->collect($bundle, 'app'),
            'console' => static fn() => $console->collectCommand($invocation),
            'db' => static function () use ($db): void {
                $db->begin('SELECT 1', 1.0, []);
                $db->end('SELECT 1', 1.5);
            },
            'dump' => static fn() => $dump->collect(['item' => 7], 3, false, []),
            'event' => static fn() => $events->record($event),
            'log' => static fn() => $target->collect($logs, false),
            'mail' => static fn() => $mail->collect($letter),
            'profiling' => static fn() => $profiles->export($spans),
            'user' => static fn() => $user->collectResponse($response),
        ];
        $collector = $web->collector($name) ?? $cli->collector($name);

        if ($collector !== null && isset($operations[$name])) {
            $feed = $operations[$name];
            $this->operation = static function () use ($collector, $feed, $name): array|null {
                $collector->startup();

                $entries = in_array($name, ['log', 'profiling', 'event', 'db'], true) ? 8 : 1;

                for ($i = 0; $i < $entries; $i++) {
                    $feed();
                }

                $payload = $collector->capture();
                $collector->shutdown();

                return $payload;
            };
        } else {
            $this->operation = match ($name) {
                'webBare' => static fn() => $middleware->process(
                    $request,
                    $idle,
                ),
                'webPlain' => static fn() => $handler->handle($request),
                'web', 'webJson', 'webDenied', 'webDebug', 'webBusy' => static function () use (
                    $middleware,
                    $request,
                    $handler,
                    $deferred,
                ): ResponseInterface {
                    $result = $middleware->process($request, $handler);
                    $deferred->finalize();

                    return $result;
                },
                'command', 'commandMail', 'commandBusy', 'commandSkip' => static function () use (
                    $listener,
                    $start,
                    $stop,
                    $skip,
                    $record,
                    $name,
                    $mail,
                    $letter,
                    $deferred,
                ): void {
                    $listener->onCommand($start);

                    if (!$skip) {
                        $record();
                    }

                    if ($name === 'commandMail') {
                        $mail->collect($letter);
                    }

                    $listener->onTerminate($stop);
                    $deferred->finalize();
                },
                'worker' => $record,
                'listenerInput' => static fn() => CommandInvocation::fromInput($command, $input, $policy),
                'deferred' => static function () use ($deferred, $finish): void {
                    $deferred->arm($finish);
                    $deferred->disarm();
                    $deferred->defer($finish);
                    $deferred->finalize();
                },
                'dispatch', 'dispatchIdle' => static fn() => $dispatch->dispatch($event),
                'dispatchPlain' => static fn() => $plain->dispatch($event),
                'connection' => static fn() => ConnectionInstrumentation::apply($container),
                'query', 'queryPlain' => static fn() => $connection->createCommand('SELECT 7')->queryScalar(),
                'logTarget' => static function () use ($target, $logs, $volume): void {
                    for ($i = 0; $i < $volume; $i++) {
                        $target->collect($logs, false);
                    }
                },
                'profileTarget' => static function () use ($profiles, $spans, $volume): void {
                    for ($i = 0; $i < $volume; $i++) {
                        $profiles->export($spans);
                    }
                },
                'writer' => static fn() => $writer->write($summary),
                'storage' => static fn() => $store->writeSnapshotResult($snapshot, 1),
                'lease' => static function () use ($lease): int {
                    $lease->acquire();
                    $limit = $lease->cutoff(PHP_INT_MAX);
                    $lease->release();

                    return $limit;
                },
                'mailFile' => static fn() => $files->write('inventory'),
                'sweep' => static fn() => $files->reconcile([]),
                default => throw new RuntimeException($name),
            };
        }

        $result = ($this->operation)();

        $manifest = array_values($store->loadManifest());
        $saved = isset($manifest[0]) ? $store->readSnapshot($manifest[0]->tag) : null;
        $json = json_encode($result, JSON_THROW_ON_ERROR);

        $records = static function () use ($saved, $volume): bool {
            foreach (['log', 'event', 'profiling'] as $panel) {
                $entries = $saved?->panels[$panel]['entries'] ?? null;

                if (!is_array($entries) || count($entries) !== $volume) {
                    return false;
                }
            }

            return true;
        };
        $valid = match ($name) {
            'web', 'webJson', 'webBusy' => $result instanceof ResponseInterface
                && $result->getHeaderLine('X-Debug-Tag') === $saved?->summary->tag
                && $saved->summary->method === 'POST' && $saved->failures === []
                && $records()
                && str_contains((string) $result->getBody(), '/debug/toolbar') === ($name !== 'webJson'),
            'webPlain', 'webBare', 'webDenied', 'webDebug' => $result === $response && $manifest === [],
            'command', 'commandMail', 'commandBusy' => $saved?->summary->method === 'CONSOLE'
                && $saved->failures === [] && $saved->summary->statusCode === 0
                && $records()
                && $saved->summary->mailCount === ($name === 'commandMail' ? 1 : 0)
                && str_contains($saved->summary->url, '--password=[redacted]'),
            'commandSkip' => $manifest === [] && !$deferred->isPending(),
            'listenerInput' => $result instanceof CommandInvocation
                && $result->commandLine === 'inventory 7 --verbose --password=[redacted]',
            'worker' => count($profiles->messages()) === $volume && count($target->messages()) === $volume,
            'logTarget' => $target->messages() === array_fill(0, $volume, $message),
            'profileTarget' => $profiles->messages() === array_fill(0, $volume, $span),
            'deferred' => $done === 1 && !$deferred->isPending(),
            'dispatch' => $result === $event
                && is_array($rows = $events->capture()['entries'] ?? null)
                && array_column($rows, 'class') === [stdClass::class],
            'dispatchIdle', 'dispatchPlain' => $result === $event && $events->capture() === null,
            'query' => $result === '7'
                && is_array($rows = $db->capture()['entries'] ?? null)
                && array_column($rows, 'query') === ['SELECT 7'],
            'queryPlain' => $result === '7' && $db->capture() === null,
            'connection' => $connection->getPdo()?->prepare('SELECT 7') instanceof DebugStatement,
            'writer', 'storage' => $saved?->summary->tag === 'abc123',
            'lease' => is_int($result) && $result < PHP_INT_MAX && glob($directory . '/*.lease') === [],
            'mailFile' => is_string($result) && file_get_contents($directory . '/' . $result) === 'inventory',
            'sweep' => is_array($remaining = glob($directory . '/*.eml')) && count($remaining) === 128,
            'request' => str_contains($json, '[redacted]') && !str_contains($json, 'fixture'),
            'user' => str_contains($json, 'admin@example.com') && !str_contains($json, 'secret'),
            'asset' => str_contains($json, '"app"'),
            'console' => str_contains($json, $invocation->commandLine),
            'mail' => str_contains($json, 'inventory') && str_contains($json, '.eml'),
            'db' => substr_count($json, 'SELECT 1') === 8,
            'dump' => str_contains($json, 'item'),
            'event' => substr_count($json, 'stdClass') >= 8,
            default => substr_count($json, 'inventory') === 8,
        };

        if (!$valid) {
            throw new RuntimeException(
                "Wrong branch: $name. $json " . json_encode($saved, JSON_THROW_ON_ERROR),
            );
        }

        if ($skip) {
            $control = new ConsoleCapture($cli, $store, $options, $deferred, skipCommands: []);

            $control->onCommand($start);
            $control->onTerminate($stop);
            $deferred->finalize();

            if (count($store->loadManifest()) !== 1) {
                throw new RuntimeException(
                    'The same command must run without the skip list.',
                );
            }
        }

        if ($name === 'webDenied' || $name === 'webDebug') {
            $allowed = $name === 'webDenied'
                ? new ServerRequest(
                    ['REMOTE_ADDR' => '127.0.0.1'],
                    parsedBody: $request->getParsedBody(),
                    method: $request->getMethod(),
                    uri: $request->getUri(),
                    headers: $request->getHeaders(),
                )
                : $request->withUri($request->getUri()->withPath('/inventory'));
            $middleware->process($allowed, $handler);
            $deferred->finalize();

            if (count($store->loadManifest()) !== 1) {
                throw new RuntimeException('Expected capture with the exclusion removed.');
            }
        }

        $files->releaseLease();
        $target->reset();
        $profiles->reset();
    }

    public function run(): void
    {
        for ($i = 0; $i < $this->count; $i++) {
            ($this->operation)();
        }
    }
}
