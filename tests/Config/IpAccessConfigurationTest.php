<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Config;

use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Storage\SnapshotStore;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{ResponseFactoryInterface, StreamFactoryInterface};
use Yii3\Debug\Action\ToolbarDataAction;
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Middleware\{DebugRouteMiddleware, RequestCaptureMiddleware};
use Yii3\Debug\Tests\Provider\IpAccessConfigurationProvider;
use Yii3\Debug\Tests\Support\{HelperFactory, MiddlewareFactory, PackageConfiguration, TemporaryDirectory};
use Yii3\Debug\Tests\Support\Stubs\DebugActionStub;
use Yii3\Debug\Web\DebugRequestHandler;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\{AssetLoader, AssetManager, AssetPublisher};
use Yiisoft\View\WebView;

use function array_keys;
use function array_merge_recursive;
use function dirname;
use function str_contains;

/**
 * Tests the packaged IP policy shared by {@see DebugRouteMiddleware} and {@see RequestCaptureMiddleware}.
 *
 * {@see IpAccessConfigurationProvider} for test case data providers.
 */
#[Group('toolbar')]
final class IpAccessConfigurationTest extends TestCase
{
    public function testRecursiveParameterMergePreservesAnExplicitEmptyList(): void
    {
        // The HTTP runner merges list entries instead of replacing them.
        $params = array_merge_recursive(
            PackageConfiguration::params(),
            ['yii3/debug' => ['allowedIPs' => []]],
        );

        $debug = $params['yii3/debug'] ?? null;

        self::assertIsArray(
            $debug,
            'The debugger parameters must be available.',
        );
        self::assertSame(
            [],
            $debug['allowedIPs'] ?? null,
            'Package defaults must not add addresses to an empty list.',
        );
    }

    /**
     * @param array{allowedIPs?: list<string>} $debug Application overrides for the debugger.
     * @param string $ip Client address reported by the server.
     * @param bool $allowed Whether the client may access the debugger and have requests captured.
     */
    #[DataProviderExternal(IpAccessConfigurationProvider::class, 'allowlists')]
    public function testRoutesAndCaptureHonorTheSameAllowlist(array $debug, string $ip, bool $allowed): void
    {
        $root = TemporaryDirectory::create('debug-ip-policy-');

        try {
            $params = PackageConfiguration::params($debug);

            $aliases = new Aliases(
                [
                    '@assets' => $root . '/assets',
                    '@assetsUrl' => '/assets',
                    '@vendor' => dirname(__DIR__, 2) . '/vendor',
                    '@yii3DebugViews' => '@vendor/php-forge/debug-core/resources/views',
                ],
            );

            $store = new SnapshotStore($root . '/debug', 0o700, 0o600);

            $deferred = MiddlewareFactory::deferredCapture();

            $container = PackageConfiguration::container(
                $debug,
                [
                    ...PackageConfiguration::serviceDefinitions('toolbar', $params),
                    Aliases::class => $aliases,
                    AssetManager::class => (new AssetManager($aliases, new AssetLoader($aliases)))
                        ->withPublisher(new AssetPublisher($aliases)),
                    CollectorCoordinator::class => new CollectorCoordinator([]),
                    DebugRequestHandler::class => DebugRequestHandler::class,
                    DeferredCapture::class => $deferred,
                    ResponseFactoryInterface::class => HelperFactory::createResponseFactory(),
                    SnapshotStore::class => $store,
                    StreamFactoryInterface::class => HelperFactory::createStreamFactory(),
                    ToolbarDataAction::class => static fn(): DebugActionStub => new DebugActionStub('toolbar'),
                    WebView::class => new WebView(),
                ],
            );

            $route = $container->get(DebugRouteMiddleware::class);
            $capture = $container->get(RequestCaptureMiddleware::class);

            self::assertInstanceOf(
                DebugRouteMiddleware::class,
                $route,
                'The route middleware must resolve.',
            );
            self::assertInstanceOf(
                RequestCaptureMiddleware::class,
                $capture,
                'The capture middleware must resolve.',
            );

            $response = HelperFactory::createResponse(
                200,
                ['Content-Type' => 'text/html'],
                '<body>App</body>',
            );
            $pipeline = MiddlewareFactory::pipeline(
                [
                    $route,
                    $capture,
                ],
                MiddlewareFactory::handler($response),
            );

            $server = ['REMOTE_ADDR' => $ip];

            $debugger = $pipeline->handle(HelperFactory::createRequest('GET', '/debug/toolbar', serverParams: $server));
            $page = $pipeline->handle(HelperFactory::createRequest('GET', '/page', serverParams: $server));

            $pending = $deferred->isPending();
            $deferred->finalize();

            self::assertSame(
                $allowed ? 200 : 403,
                $debugger->getStatusCode(),
                'The debugger must deny clients outside the allowlist.',
            );
            self::assertSame(
                $allowed ? 'toolbar' : '',
                $debugger->getHeaderLine('X-Debug-Action'),
                'Only allowed clients may reach the toolbar action.',
            );
            self::assertSame(
                $allowed,
                $pending,
                'Only allowed requests may arm a capture.',
            );
            self::assertSame(
                $allowed,
                $page->hasHeader('X-Debug-Tag'),
                'Only captured responses may carry a tag.',
            );
            self::assertSame(
                $allowed,
                str_contains((string) $page->getBody(), '<yii-debug-toolbar'),
                'Only captured pages may include the toolbar.',
            );
            self::assertSame(
                $allowed ? [$page->getHeaderLine('X-Debug-Tag')] : [],
                array_keys($store->loadManifest()),
                'History must contain only the allowed application request.',
            );

            if ($allowed === false) {
                self::assertSame(
                    $response,
                    $page,
                    'A denied client must receive the untouched application response.'
                );
            }
        } finally {
            TemporaryDirectory::remove($root);
        }
    }
}
