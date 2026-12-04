<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests;

use InvalidArgumentException;
use PHPForge\Debug\Helper\Trace;
use PHPForge\Debug\Panel\Asset\AssetSnapshot;
use PHPForge\Debug\Panel\Event\{EventRow, EventSnapshot};
use PHPForge\Debug\Panel\Log\LogSnapshot;
use PHPForge\Debug\Panel\Profile\ProfilingSnapshot;
use PHPForge\Debug\Panel\Request\RequestSnapshot;
use PHPForge\Debug\{Panel, PanelView};
use PHPForge\Debug\Storage\{DebugSnapshot, PanelFailure, RequestSummary, SnapshotStore};
use PHPForge\Debug\Toolbar\ToolbarItem;
use PHPForge\Inertia\Debug\InertiaPanel;
use PHPForge\Vite\Debug\VitePanel;
use PHPForge\Vite\Vite;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii3\Debug\ExtensionRegistry;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Panel\{
    AssetPanel,
    EventPanel,
    ExtensionPanelInterface,
    LogPanel,
    MailPanel,
    ProfilingPanel,
    ProviderPanel,
    RequestPanel,
    ToolbarPanelProviderInterface,
};
use Yii3\Debug\Tests\Support\Stubs\UrlGeneratorStub;
use Yii3\Debug\Tests\Support\TemporaryDirectory;
use Yii3\Debug\ToolbarDataFactory;
use Yii3\Debug\Web\DebugUrlGenerator;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\{AssetLoader, AssetManager, AssetPublisher};

use function array_map;
use function sys_get_temp_dir;

use const PHP_VERSION;

/**
 * Unit tests for the minimal toolbar payload.
 */
#[Group('toolbar')]
final class ToolbarDataFactoryTest extends TestCase
{
    public function testCapturedPanelWithoutToolbarProviderIsOmitted(): void
    {
        $panel = self::createStub(ExtensionPanelInterface::class);

        $panel
            ->method('id')
            ->willReturn('details-only');

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['details-only' => ['value' => true]],
            [],
        );
        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([$panel])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [],
            $payload['items'],
            'A details-only extension panel must not create an empty toolbar panel.',
        );
    }

    public function testConfigurationMethodsPreserveExistingSettings(): void
    {
        $snapshot = $this->snapshot($this->inertiaPayload('Site/Index'));

        $default = new ToolbarDataFactory($this->assetManager());
        $original = new ToolbarDataFactory(
            $this->assetManager(),
            new ToolbarOptions(routePrefix: '/developer/debug/', position: 'top', height: 65),
        );

        $withPanels = $original->withExtensionPanels([new ProviderPanel(new InertiaPanel())]);

        self::assertSame(
            [
                'indexUrl' => '/debug',
                'position' => 'bottom',
                'defaultHeight' => 50,
                'panelIds' => [],
            ],
            $this->configurationState($default, $snapshot),
            'Omitted options must keep the documented defaults.',
        );
        self::assertSame(
            [
                'indexUrl' => '/developer/debug',
                'position' => 'top',
                'defaultHeight' => 65,
                'panelIds' => [],
            ],
            $this->configurationState($original, $snapshot),
            'Panel configuration must not mutate the original factory.',
        );
        self::assertSame(
            [
                'indexUrl' => '/developer/debug',
                'position' => 'top',
                'defaultHeight' => 65,
                'panelIds' => ['inertia'],
            ],
            $this->configurationState($withPanels, $snapshot),
            'Panel configuration must retain the route prefix and the presentation.',
        );
    }

    public function testCreateExposesOnlyYiiPhpAndAjaxMetadata(): void
    {
        $toolbarDataFactory = new ToolbarDataFactory($this->assetManager());

        $payload = $toolbarDataFactory
            ->create('request-1')
            ->jsonSerialize();

        self::assertSame(
            'request-1',
            $payload['tag'],
            'Toolbar payload must preserve the request tag.',
        );
        self::assertSame(
            '/debug',
            $payload['indexUrl'],
            'The toolbar title must link to request history.',
        );
        self::assertSame(
            '/debug/view?tag=request-1&panel=config',
            $payload['configUrl'],
            'The Yii chip must link to the live Configuration page.',
        );
        self::assertSame(
            [],
            $payload['items'],
            'No diagnostic panels must be exposed.',
        );
        self::assertSame(
            '/debug/php-info',
            $payload['phpInfoUrl'],
            'The PHP chip must link to phpinfo.',
        );
        self::assertSame(
            PHP_VERSION,
            $payload['phpVersion'],
            'Toolbar payload must expose the current PHP version.',
        );
        self::assertSame(
            '3',
            $payload['yiiVersion'],
            'Toolbar payload must expose the Yii major version.',
        );
        self::assertStringEndsWith(
            '/svg/',
            $payload['iconBaseUrl'],
            'AJAX icons must use the published SVG path.',
        );
        self::assertSame(
            $payload['logo'],
            $payload['iconBaseUrl'] . 'yii.svg',
            'The icon base URL must keep the complete published directory.',
        );
    }

    public function testCreateForSnapshotBuildsEveryUrlOnTheApplicationUriPrefix(): void
    {
        $toolbarDataFactory = (
            new ToolbarDataFactory(
                $this->assetManager(),
                new ToolbarOptions(routePrefix: '/ignored'),
                new DebugUrlGenerator('/debug', new UrlGeneratorStub('/api')),
            )
        )->withExtensionPanels([new LogPanel(Trace::create())]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'log' => LogSnapshot::capture(
                    [
                        ['slow query detected', 2, 'app.db', 2.0, [], 2048],
                        ['database went away', 1, 'app.db', 3.0, [], 4096],
                    ],
                )->jsonSerialize(),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                'indexUrl' => '/api/debug',
                'configUrl' => '/api/debug/view?tag=request-1&panel=config',
                'phpInfoUrl' => '/api/debug/php-info',
            ],
            [
                'indexUrl' => $payload['indexUrl'],
                'configUrl' => $payload['configUrl'],
                'phpInfoUrl' => $payload['phpInfoUrl'],
            ],
            'Navigation URLs must start with the URI prefix.',
        );
        self::assertSame(
            [
                '/api/debug/view?tag=request-1&panel=log',
                '/api/debug/view?tag=request-1&panel=log&Log%5Blevel%5D=1',
                '/api/debug/view?tag=request-1&panel=log&Log%5Blevel%5D=2',
            ],
            [
                $payload['items'][0]['url'] ?? null,
                $payload['items'][0]['items'][1]['url'] ?? null,
                $payload['items'][0]['items'][2]['url'] ?? null,
            ],
            'Panel and filter URLs must start with the URI prefix.',
        );
    }

    public function testCreateForSnapshotContinuesPastFailedSkippedAndEmptyPanels(): void
    {
        $failed = self::createStub(ExtensionPanelInterface::class);

        $failed
            ->method('id')
            ->willReturn('failed');
        $failed
            ->method('name')
            ->willReturn('Failed');

        $detailsOnly = self::createStub(ExtensionPanelInterface::class);

        $detailsOnly
            ->method('id')
            ->willReturn('details-only');

        $throwing = self::createStub(ToolbarPanelProviderInterface::class);

        $throwing
            ->method('hasContent')
            ->willReturn(true);
        $throwing
            ->method('id')
            ->willReturn('throwing');
        $throwing
            ->method('toolbarItems')
            ->willThrowException(new RuntimeException('Broken metrics.'));

        $empty = self::createStub(ToolbarPanelProviderInterface::class);

        $empty
            ->method('hasContent')
            ->willReturn(true);
        $empty
            ->method('id')
            ->willReturn('empty');
        $empty
            ->method('toolbarItems')
            ->willReturn([]);

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'details-only' => ['value' => true],
                'throwing' => ['value' => true],
                'empty' => ['value' => true],
                'event' => (new EventSnapshot(
                    [new EventRow(1.0, 'App\\Event\\FirstEvent', 'App\\Event\\FirstEvent', '0', '')],
                ))->jsonSerialize(),
            ],
            [
                'failed' => PanelFailure::fromThrowable(
                    PanelFailure::CAPTURE,
                    new RuntimeException('Unable to capture.'),
                ),
            ],
        );

        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([$failed, $detailsOnly, $throwing, $empty, new EventPanel()])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            ['failed', 'throwing', 'event'],
            array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
            'Panels after a failed, skipped, or empty one must still be listed.',
        );
    }

    public function testCreateForSnapshotExposesOneEventCounter(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new EventPanel()]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'event' => (new EventSnapshot(
                    [
                        new EventRow(1.0, 'App\\Event\\FirstEvent', 'App\\Event\\FirstEvent', '0', ''),
                        new EventRow(2.0, 'App\\Event\\SecondEvent', 'App\\Event\\SecondEvent', '0', ''),
                    ],
                ))->jsonSerialize(),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'event',
                    'title' => 'Events',
                    'url' => '/debug/view?tag=request-1&panel=event',
                    'icon' => 'events',
                    'items' => [
                        [
                            'value' => '2',
                            'status' => 'default',
                            'id' => 'total',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'Events must contribute one total counter regardless of the captured event classes.',
        );
    }

    public function testCreateForSnapshotExposesPanelFailuresAsDangerItems(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new ProviderPanel(new InertiaPanel())]);

        $failure = PanelFailure::fromThrowable(
            PanelFailure::CAPTURE,
            new RuntimeException('Unable to capture Inertia.'),
        );

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [],
            ['inertia' => $failure],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'inertia',
                    'title' => 'Inertia',
                    'url' => '/debug/view?tag=request-1&panel=inertia',
                    'extension' => true,
                    'items' => [
                        [
                            'label' => 'Inertia',
                            'value' => 'error',
                            'status' => 'danger',
                            'title' => 'Unable to capture Inertia.',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'A failed extension capture must match the Yii2 danger-item envelope.',
        );
    }

    public function testCreateForSnapshotExposesProfilingMetricsWithoutATextTitle(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new ProfilingPanel()]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'profiling' => (new ProfilingSnapshot(2_097_152, 0.25, [], []))->jsonSerialize(),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'profiling',
                    'title' => '',
                    'url' => '/debug/view?tag=request-1&panel=profiling',
                    'icon' => 'profiling',
                    'items' => [
                        [
                            'value' => '250 ms',
                            'status' => 'default',
                            'title' => 'Total processing time',
                        ],
                        [
                            'value' => '2.000 MB',
                            'status' => 'default',
                            'title' => 'Peak memory',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'Profiling must match the Yii2 gauge, neutral time/memory chips, and hidden text-title contract.',
        );
    }

    public function testCreateForSnapshotExposesRequestBeforeExtensions(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new RequestPanel(), new ProviderPanel(new InertiaPanel())]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'request' => RequestSnapshot::capture(
                    [
                        'route' => 'site/index',
                        'statusCode' => 201,
                    ],
                )->jsonSerialize(),
                'inertia' => $this->inertiaPayload('Site/Index'),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'request',
                    'title' => 'Request',
                    'url' => '/debug/view?tag=request-1&panel=request',
                    'icon' => 'request',
                    'items' => [
                        [
                            'value' => 'site/index',
                            'status' => 'default',
                            'title' => 'Resolved route: site/index',
                            'id' => 'route',
                        ],
                        [
                            'value' => '201',
                            'status' => 'status-2xx',
                            'title' => 'Status code: 201 Created',
                            'id' => 'status',
                        ],
                    ],
                ],
                [
                    'id' => 'inertia',
                    'title' => 'Inertia',
                    'url' => '/debug/view?tag=request-1&panel=inertia',
                    'icon' => 'inertia',
                    'extension' => true,
                    'items' => [
                        [
                            'value' => 'Site/Index',
                            'status' => 'default',
                            'title' => 'Inertia component',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'The combined Request route and status must precede opt-in extension metrics like Yii2.',
        );
    }

    public function testCreateForSnapshotExposesTheInertiaComponentPanel(): void
    {
        $toolbarDataFactory = (
            new ToolbarDataFactory(
                $this->assetManager(),
                new ToolbarOptions(routePrefix: '/developer/debug/', position: 'top', height: 65),
            )
        )->withExtensionPanels([new ProviderPanel(new InertiaPanel())]);

        $payload = $toolbarDataFactory
            ->createForSnapshot($this->snapshot($this->inertiaPayload('Site/Index')))
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'inertia',
                    'title' => 'Inertia',
                    'url' => '/developer/debug/view?tag=request-1&panel=inertia',
                    'icon' => 'inertia',
                    'extension' => true,
                    'items' => [
                        [
                            'value' => 'Site/Index',
                            'status' => 'default',
                            'title' => 'Inertia component',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'A captured Inertia component must match the Yii2 toolbar panel contract.',
        );
        self::assertSame(
            'top',
            $payload['position'],
            'Immutable presentation changes must retain extension panels.',
        );
        self::assertSame(
            65,
            $payload['defaultHeight'],
            'Immutable height changes must retain extension panels.',
        );
    }

    public function testCreateForSnapshotExposesTheViteModePanel(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new ProviderPanel(new VitePanel())]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['vite' => $this->vitePayload()],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'vite',
                    'title' => 'Vite',
                    'url' => '/debug/view?tag=request-1&panel=vite',
                    'icon' => 'brand-javascript',
                    'extension' => true,
                    'items' => [
                        [
                            'value' => 'Production',
                            'status' => 'default',
                            'title' => 'Vite mode',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'A captured Vite integration must match the Yii2 toolbar panel contract.',
        );
    }

    public function testCreateForSnapshotIsolatesMalformedInertiaPayloads(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new ProviderPanel(new InertiaPanel())]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['inertia' => []],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertCount(
            1,
            $payload['items'],
            'A malformed extension must remain isolated to one toolbar panel.',
        );

        $panel = $payload['items'][0];

        self::assertArrayNotHasKey(
            'icon',
            $panel,
            'A failed extension panel must use the Yii2 error presentation.',
        );
        self::assertSame(
            'inertia',
            $panel['id'],
            'The failed toolbar panel must retain its stable identifier.',
        );
        self::assertCount(
            1,
            $panel['items'],
            'A malformed extension must expose one isolated error metric.',
        );

        $item = $panel['items'][0];

        self::assertSame(
            'danger',
            $item['status'],
            'A malformed captured payload must become a danger item instead of breaking the endpoint.',
        );
        self::assertSame(
            'error',
            $item['value'],
            'A malformed captured payload must expose an error value.',
        );
        self::assertArrayHasKey(
            'title',
            $item,
            'A malformed captured payload must expose its redacted diagnostic.',
        );
        self::assertStringContainsString(
            'Invalid decoded Inertia diagnostics.',
            $item['title'],
            'The danger-item tooltip must contain the redacted presentation diagnostic.',
        );
    }

    public function testCreateForSnapshotKeepsExtensionChipsInRegisteredOrderRegardlessOfNameCase(): void
    {
        $panels = [];

        foreach (['beta' => 'Beta', 'alpha' => 'alpha'] as $id => $name) {
            $panel = self::createStub(ToolbarPanelProviderInterface::class);

            $panel
                ->method('hasContent')
                ->willReturn(true);
            $panel
                ->method('id')
                ->willReturn($id);
            $panel
                ->method('name')
                ->willReturn($name);
            $panel
                ->method('toolbarItems')
                ->willReturn([ToolbarItem::create($name)]);

            $panels[] = $panel;
        }

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'beta' => ['value' => true],
                'alpha' => ['value' => true],
            ],
            [],
        );

        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels($panels)
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            ['beta', 'alpha'],
            array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
            'Name case must not reorder registered chips.',
        );
    }

    public function testCreateForSnapshotKeepsFailedBuiltInChipsInline(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new RequestPanel()]);

        $failure = PanelFailure::fromThrowable(
            PanelFailure::CAPTURE,
            new RuntimeException('Unable to capture the request.'),
        );

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [],
            ['request' => $failure],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'request',
                    'title' => 'Request',
                    'url' => '/debug/view?tag=request-1&panel=request',
                    'items' => [
                        [
                            'label' => 'Request',
                            'value' => 'error',
                            'status' => 'danger',
                            'title' => 'Unable to capture the request.',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'A failed built-in chip must omit the key.',
        );
    }

    public function testCreateForSnapshotKeepsIdleExtensionChip(): void
    {
        $snapshot = new DebugSnapshot(RequestSummary::create('request-1'), ['idle' => []], []);
        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new ProviderPanel($this->idleProvider())])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            ['idle'],
            array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
            'An enabled extension must stay visible on an idle capture.',
        );
        self::assertSame(
            '0',
            $payload['items'][0]['items'][0]['value'] ?? null,
            'The idle metric must reach the chip.',
        );
    }

    public function testCreateForSnapshotKeepsMalformedAssetChip(): void
    {
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['asset' => ['bundles' => 'broken', 'vite' => null]],
            [],
        );
        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new AssetPanel()])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            'asset',
            $payload['items'][0]['id'] ?? null,
            'A malformed capture must keep its chip.',
        );
        self::assertSame(
            'danger',
            $payload['items'][0]['items'][0]['status'] ?? null,
            'The failure must surface as a danger metric.',
        );
    }

    public function testCreateForSnapshotKeepsTheGivenPanelOrder(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels(
                [new ProviderPanel(new VitePanel()), new ProviderPanel(new InertiaPanel()), new RequestPanel()],
            );
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'vite' => $this->vitePayload(),
                'inertia' => $this->inertiaPayload('Site/Index'),
                'request' => RequestSnapshot::capture(['statusCode' => 200])->jsonSerialize(),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            ['vite', 'inertia', 'request'],
            array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
            'Order must be the one given; the registry owns the ordering.',
        );
    }

    public function testCreateForSnapshotKeepsThePanelUrlWhenSeveralItemsAreLinked(): void
    {
        $panel = self::createStub(ToolbarPanelProviderInterface::class);

        $panel
            ->method('hasContent')
            ->willReturn(true);
        $panel
            ->method('id')
            ->willReturn('mail');
        $panel
            ->method('name')
            ->willReturn('Mail');
        $panel
            ->method('toolbarItems')
            ->willReturn(
                [
                    ToolbarItem::create('1')->withUrl('/debug/view?tag=request-0&panel=mail'),
                    ToolbarItem::create('2')->withUrl('/debug/view?tag=request-2&panel=mail'),
                ],
            );

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['mail' => ['messages' => []]],
            [],
        );

        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([$panel])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            '/debug/view?tag=request-1&panel=mail',
            $payload['items'][0]['url'] ?? null,
            'Panel target must stay on the current capture.',
        );
    }

    public function testCreateForSnapshotKeepsThePanelUrlWhenTheOnlyItemIsNotLinked(): void
    {
        foreach (['no URL' => null, 'empty URL' => ''] as $case => $itemUrl) {
            $panel = self::createStub(ToolbarPanelProviderInterface::class);

            $panel->method('hasContent')->willReturn(true);
            $panel->method('id')->willReturn('mail');
            $panel->method('name')->willReturn('Mail');
            $panel->method('toolbarItems')->willReturn([ToolbarItem::create('1')->withUrl($itemUrl)]);

            $snapshot = new DebugSnapshot(
                RequestSummary::create('request-1'),
                ['mail' => ['messages' => []]],
                [],
            );

            $payload = (new ToolbarDataFactory($this->assetManager()))
                ->withExtensionPanels([$panel])
                ->createForSnapshot($snapshot)
                ->jsonSerialize();

            self::assertSame(
                '/debug/view?tag=request-1&panel=mail',
                $payload['items'][0]['url'] ?? null,
                "Panel target must stay on the current capture ({$case}).",
            );
        }
    }

    public function testCreateForSnapshotLinksLogSeverityMetricsToTheirFilters(): void
    {
        $toolbarDataFactory = (
            new ToolbarDataFactory($this->assetManager(), new ToolbarOptions(routePrefix: '/developer/debug/'))
        )->withExtensionPanels([new LogPanel(Trace::create())]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'log' => LogSnapshot::capture(
                    [
                        ['request started', 4, 'application', 1.0, [], 1024],
                        ['slow query detected', 2, 'app.db', 2.0, [], 2048],
                        ['database went away', 1, 'app.db', 3.0, [], 4096],
                    ],
                )->jsonSerialize(),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [
                [
                    'id' => 'log',
                    'title' => 'Logs',
                    'url' => '/developer/debug/view?tag=request-1&panel=log',
                    'icon' => 'logs',
                    'items' => [
                        [
                            'value' => '3',
                            'status' => 'default',
                            'id' => 'total',
                        ],
                        [
                            'label' => 'Errors',
                            'value' => '1',
                            'status' => 'danger',
                            'url' => '/developer/debug/view?tag=request-1&panel=log&Log%5Blevel%5D=1',
                            'id' => 'errors',
                        ],
                        [
                            'label' => 'Warnings',
                            'value' => '1',
                            'status' => 'warning',
                            'url' => '/developer/debug/view?tag=request-1&panel=log&Log%5Blevel%5D=2',
                            'id' => 'warnings',
                        ],
                    ],
                ],
            ],
            $payload['items'],
            'Logs toolbar severity metrics must open the corresponding filtered panel without changing the total.',
        );
    }

    public function testCreateForSnapshotOmitsAssetChipWithoutBundlesAndWithoutVite(): void
    {
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'asset' => (new AssetSnapshot([], null))->jsonSerialize(),
                'idle' => [],
            ],
            [],
        );
        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new AssetPanel(), new ProviderPanel($this->idleProvider())])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            ['idle'],
            array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
            'A capture describing nothing must drop out without hiding the chips that follow.',
        );
    }

    public function testCreateForSnapshotOmitsEventCounterWithoutEvents(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new EventPanel()]);
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['event' => (new EventSnapshot([]))->jsonSerialize()],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            [],
            $payload['items'],
            'An empty Events capture must not create a zero-value toolbar counter.',
        );
    }

    public function testCreateForSnapshotOmitsInertiaWithoutAComponent(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([new ProviderPanel(new InertiaPanel())]);

        $payload = $toolbarDataFactory
            ->createForSnapshot($this->snapshot($this->inertiaPayload(null)))
            ->jsonSerialize();

        self::assertSame(
            [],
            $payload['items'],
            'An Inertia capture without a component must not create an empty toolbar panel.',
        );
    }

    public function testCreateForSnapshotPlacesBuiltInChipsBeforeEarlierRegisteredExtensions(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels(
                ExtensionRegistry::create(panels: [new InertiaPanel()])->panelsWithBuiltIns([new RequestPanel()]),
            );
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'inertia' => $this->inertiaPayload('Site/Index'),
                'request' => RequestSnapshot::capture(['statusCode' => 200])->jsonSerialize(),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            ['request', 'inertia'],
            array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
            'Built-in chips must lead regardless of registration.',
        );
    }

    public function testCreateForSnapshotPointsTheMailChipAtThePostThatSentTheMail(): void
    {
        $root = TemporaryDirectory::create('yii3-debug-toolbar-mail-');

        try {
            $store = new SnapshotStore($root, 0o700, 0o600);

            foreach ([['post', 'POST', 1], ['get', 'GET', 0]] as [$tag, $method, $mailCount]) {
                $store->writeSnapshot(
                    new DebugSnapshot(
                        RequestSummary::create($tag)
                            ->withRequest('http://localhost/contact', $method, '127.0.0.1', 1_700_000_000.0, false)
                            ->withMail($mailCount, []),
                        [],
                        [],
                    ),
                    50,
                );
            }

            $payload = (new ToolbarDataFactory($this->assetManager()))
                ->withExtensionPanels([new MailPanel($store)])
                ->createForSnapshot(new DebugSnapshot(RequestSummary::create('get'), ['mail' => ['entries' => []]], []))
                ->jsonSerialize();
        } finally {
            TemporaryDirectory::remove($root);
        }

        self::assertSame(
            [
                'id' => 'mail',
                'title' => 'Mail',
                'url' => '/debug/view?tag=post&panel=mail',
                'icon' => 'mail',
                'items' => [
                    [
                        'value' => '1',
                        'status' => 'cross-request',
                        'title' => 'Sent in the previous request (POST /contact) — open it.',
                        'url' => '/debug/view?tag=post&panel=mail',
                    ],
                ],
            ],
            $payload['items'][0] ?? null,
            'Chip must match the Yii2 cross-request payload.',
        );
    }

    public function testCreateForSnapshotPointsThePanelUrlAtTheOnlyLinkedItem(): void
    {
        $panel = self::createStub(ToolbarPanelProviderInterface::class);

        $panel
            ->method('hasContent')
            ->willReturn(true);
        $panel
            ->method('id')
            ->willReturn('mail');
        $panel
            ->method('name')
            ->willReturn('Mail');
        $panel
            ->method('toolbarItems')
            ->willReturn(
                [
                    ToolbarItem::create('1')
                        ->withStatus('cross-request')
                        ->withUrl('/debug/view?tag=request-0&panel=mail'),
                ],
            );

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['mail' => ['messages' => []]],
            [],
        );

        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([$panel])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            '/debug/view?tag=request-0&panel=mail',
            $payload['items'][0]['url'] ?? null,
            'Label and badge must open the same capture.',
        );
        self::assertSame(
            '/debug/view?tag=request-0&panel=mail',
            $payload['items'][0]['items'][0]['url'] ?? null,
            'Item URL must stay unchanged.',
        );
    }

    public function testCreateForSnapshotPreservesTheBuiltInToolbarOrder(): void
    {
        $toolbarDataFactory = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels(
                [new RequestPanel(), new LogPanel(Trace::create()), new EventPanel(), new ProfilingPanel()],
            );
        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            [
                'request' => RequestSnapshot::capture(['statusCode' => 200])->jsonSerialize(),
                'log' => LogSnapshot::capture(
                    [['request started', 4, 'application', 1.0, [], 1024]],
                )->jsonSerialize(),
                'event' => (new EventSnapshot(
                    [new EventRow(2.0, 'App\\Event\\Rendered', 'App\\Event\\Rendered', '0', 'App\\Action')],
                ))->jsonSerialize(),
                'profiling' => (new ProfilingSnapshot(2_097_152, 0.25, [], []))->jsonSerialize(),
            ],
            [],
        );

        $payload = $toolbarDataFactory
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            ['request', 'log', 'event', 'profiling'],
            array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
            'The built-in toolbar must place Events immediately after Logs and before Profiling.',
        );
    }

    public function testCreateForSnapshotPreservesToolbarUrlsFromAnApplicationLogPanelOverride(): void
    {
        $panel = self::createStub(ToolbarPanelProviderInterface::class);

        $panel
            ->method('hasContent')
            ->willReturn(true);
        $panel
            ->method('id')
            ->willReturn('log');
        $panel
            ->method('name')
            ->willReturn('Application Logs');
        $panel
            ->method('toolbarItems')
            ->willReturn(
                [
                    ToolbarItem::create('1')
                        ->withLabel('Errors')
                        ->withUrl('/application/logs?severity=error')
                        ->withId('errors'),
                ],
            );

        $snapshot = new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['log' => ['application-owned' => true]],
            [],
        );

        $payload = (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([$panel])
            ->createForSnapshot($snapshot)
            ->jsonSerialize();

        self::assertSame(
            '/application/logs?severity=error',
            $payload['items'][0]['items'][0]['url'] ?? null,
            'Built-in Logs filter links must not overwrite an application panel override with the same stable ID.',
        );
    }

    public function testCreateForwardsToolbarPresentationSettings(): void
    {
        $toolbarDataFactory = new ToolbarDataFactory(
            $this->assetManager(),
            new ToolbarOptions(routePrefix: '/developer/debug/', position: 'top', height: 65),
        );

        $payload = $toolbarDataFactory
            ->create('request-1')
            ->jsonSerialize();

        self::assertSame(
            '/developer/debug/view?tag=request-1&panel=config',
            $payload['configUrl'],
            'Configured route prefix must be applied to the Yii chip URL.',
        );
        self::assertSame(
            '/developer/debug/php-info',
            $payload['phpInfoUrl'],
            'Configured route prefix must be applied to the PHP chip URL.',
        );
        self::assertSame(
            '/developer/debug',
            $payload['indexUrl'],
            'Configured route prefix must be normalized for the history URL.',
        );
        self::assertSame(
            'top',
            $payload['position'],
            'Configured toolbar position must reach the payload.',
        );
        self::assertSame(
            65,
            $payload['defaultHeight'],
            'Configured toolbar height must reach the payload.',
        );
    }

    public function testExtensionPanelIdentifiersAreNormalizedBeforeDuplicateValidation(): void
    {
        $padded = self::createStub(ExtensionPanelInterface::class);

        $padded
            ->method('id')
            ->willReturn(' request ');

        $normalized = self::createStub(ExtensionPanelInterface::class);

        $normalized
            ->method('id')
            ->willReturn('request');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Duplicate debug toolbar extension panel ID: request.',
        );

        (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([$padded, $normalized]);
    }

    public function testExtensionPanelRejectsAnEmptyNormalizedIdentifier(): void
    {
        $panel = self::createStub(ExtensionPanelInterface::class);

        $panel
            ->method('id')
            ->willReturn('   ');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Debug toolbar extension panel ID must not be empty.',
        );

        (new ToolbarDataFactory($this->assetManager()))
            ->withExtensionPanels([$panel]);
    }

    public function testInvalidToolbarItemCollectionsBecomeDangerItems(): void
    {
        $invalidCollections = [
            'associative collection' => [
                ['metric' => ToolbarItem::create('value')],
                'Debug toolbar extension panel associative collection must return a list of items.',
            ],
            'invalid item type' => [
                ['invalid'],
                'Debug toolbar extension panel invalid item type must return only ToolbarItem instances.',
            ],
        ];

        foreach ($invalidCollections as $case => [$items, $expectedMessage]) {
            $panel = self::createStub(ToolbarPanelProviderInterface::class);

            $panel
                ->method('hasContent')
                ->willReturn(true);
            $panel
                ->method('id')
                ->willReturn($case);
            $panel
                ->method('name')
                ->willReturn($case);
            $panel
                ->method('toolbarItems')
                ->willReturn($items);

            $snapshot = new DebugSnapshot(
                RequestSummary::create('request-1'),
                [$case => ['value' => true]],
                [],
            );

            $payload = (new ToolbarDataFactory($this->assetManager()))
                ->withExtensionPanels([$panel])
                ->createForSnapshot($snapshot)
                ->jsonSerialize();

            self::assertSame(
                'danger',
                $payload['items'][0]['items'][0]['status'] ?? null,
                "The {$case} must be isolated as a danger toolbar item.",
            );
            self::assertSame(
                $expectedMessage,
                $payload['items'][0]['items'][0]['title'] ?? null,
                "The {$case} must expose its validation error.",
            );
        }
    }

    public function testReturnNewInstanceWhenSettingConfiguration(): void
    {
        $factory = new ToolbarDataFactory($this->assetManager());

        self::assertNotSame(
            $factory,
            $factory->withExtensionPanels([]),
            'Should return a new instance when setting extension panels, ensuring immutability.',
        );
    }

    private function assetManager(): AssetManager
    {
        $aliases = new Aliases(
            [
                '@assets' => sys_get_temp_dir() . '/yii3-debug-toolbar-assets',
                '@assetsUrl' => '/debug-assets',
                '@vendor' => dirname(__DIR__) . '/vendor',
            ],
        );

        return (new AssetManager($aliases, new AssetLoader($aliases)))
            ->withPublisher(new AssetPublisher($aliases));
    }

    /**
     * @return array{indexUrl: string, position: string, defaultHeight: int, panelIds: list<string>}
     */
    private function configurationState(ToolbarDataFactory $factory, DebugSnapshot $snapshot): array
    {
        $payload = $factory->createForSnapshot($snapshot)->jsonSerialize();

        return [
            'indexUrl' => $payload['indexUrl'],
            'position' => $payload['position'],
            'defaultHeight' => $payload['defaultHeight'],
            'panelIds' => array_map(
                static fn(array $panel): string => $panel['id'],
                $payload['items'],
            ),
        ];
    }

    /**
     * Builds a provider that always declares a toolbar metric, the way an enabled extension reports an idle capture.
     *
     * @return Panel Declarative panel exposing one zero-valued metric.
     */
    private function idleProvider(): Panel
    {
        return new class extends Panel {
            protected const string ICON = 'inertia';
            protected const string ID = 'idle';
            protected const string TITLE = 'Idle';

            public function present(array $data): PanelView
            {
                return PanelView::create()->toolbar('Calls', 0);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function inertiaPayload(string|null $component): array
    {
        return [
            'location' => null,
            'page' => $component === null
                ? null
                : [
                    'component' => $component,
                    'props' => [],
                    'url' => '/',
                    'version' => 'v1',
                ],
            'requestHeaders' => [],
            'sharedKeys' => [],
            'statusCode' => 200,
        ];
    }

    /**
     * @param array<string, mixed> $inertiaPayload
     */
    private function snapshot(array $inertiaPayload): DebugSnapshot
    {
        return new DebugSnapshot(
            RequestSummary::create('request-1'),
            ['inertia' => $inertiaPayload],
            [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function vitePayload(): array
    {
        return [
            'components' => [
                [
                    'id' => 'vite',
                    'class' => Vite::class,
                    'implementation' => 'modern',
                    'inspectionAvailable' => true,
                    'mode' => 'production',
                    'entrypoints' => ['resources/js/app.ts'],
                    'baseUrl' => '/build',
                    'devServerUrl' => null,
                    'manifestPath' => '/app/public/build/.vite/manifest.json',
                    'includeViteClient' => null,
                    'modulePreload' => true,
                    'chunks' => [],
                ],
            ],
        ];
    }
}
