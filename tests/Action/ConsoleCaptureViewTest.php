<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Action;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\Trace;
use PHPForge\Debug\Storage\{DebugSnapshot, PanelFailure, RequestSummary, SnapshotStore};
use PHPForge\Debug\Panel\Console\ConsoleSnapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii3\Debug\Action\ConfigAction;
use Yii3\Debug\ConfigDataFactory;
use Yii3\Debug\Panel\{ConsolePanel, RequestPanel};
use Yii3\Debug\Tests\Support\{HelperFactory, TemporaryDirectory};
use Yii3\Debug\Web\DebugPageRenderer;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\{AssetLoader, AssetManager, AssetPublisher};
use Yiisoft\View\WebView;

use function dirname;

/**
 * Integration tests for {@see ConfigAction} opening console command captures on the Console panel.
 */
#[Group('console')]
final class ConsoleCaptureViewTest extends TestCase
{
    private string $root = '';

    public function testAutomaticPanelNeedsTheConsolePanel(): void
    {
        $response = $this->action($this->store(), withConsolePanel: false)(
            HelperFactory::createRequest('GET', '/debug/view?tag=command-1&panel=auto'),
        );

        self::assertStringContainsString(
            '<title>Configuration — Yii Debugger</title>',
            (string) $response->getBody(),
            'Without the Console panel, the configuration page must open.',
        );
    }

    public function testAutomaticPanelOpensAFailedCommandCapture(): void
    {
        $store = new SnapshotStore("{$this->root}/failed", 0o700, 0o600);

        $store->writeSnapshot(
            new DebugSnapshot(
                self::summary('command-1'),
                [],
                ['console' => PanelFailure::fromThrowable(PanelFailure::CAPTURE, new RuntimeException('Broken.'))],
            ),
            50,
        );

        $response = $this->action($store)(
            HelperFactory::createRequest('GET', '/debug/view?tag=command-1&panel=auto'),
        );

        self::assertStringContainsString(
            '<title>Console — Yii Debugger</title>',
            (string) $response->getBody(),
            'A failed Command capture must still open its panel.',
        );
    }

    public function testAutomaticPanelOpensTheCommandOfAConsoleCapture(): void
    {
        $response = $this->action($this->store())(
            HelperFactory::createRequest('GET', '/debug/view?tag=command-1&panel=auto'),
        );

        $body = (string) $response->getBody();

        self::assertSame(
            200,
            $response->getStatusCode(),
            'Automatic links must open a console capture.',
        );
        self::assertStringContainsString(
            '<title>Console — Yii Debugger</title>',
            $body,
            'Automatic links must open the Console panel of a console capture.',
        );
        self::assertStringContainsString(
            '/debug/view?tag=command-2&amp;panel=auto',
            $body,
            'Navigator must move to the automatic panel of the neighbor capture.',
        );
        self::assertStringNotContainsString(
            'tag=command-2&amp;panel=console',
            $body,
            'Navigator must not assume the neighbor capture holds a command.',
        );
    }

    public function testSidebarShowsACommandLineWithoutScriptNameVerbatim(): void
    {
        $response = $this->action($this->store('app:sync --force'))(
            HelperFactory::createRequest('GET', '/debug/view?tag=command-1&panel=auto'),
        );

        self::assertStringContainsString(
            '<span class="yii-debug-snapshot-url" title="app:sync --force" data-snapshot-field="url">'
            . 'app:sync --force</span>',
            (string) $response->getBody(),
            'Command line must not be read as a URL with an app: scheme.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-command-view-');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    private function action(SnapshotStore $store, bool $withConsolePanel = true): ConfigAction
    {
        $aliases = new Aliases(
            [
                '@assets' => "{$this->root}/assets",
                '@assetsUrl' => '/debug-assets',
                '@vendor' => dirname(__DIR__, 2) . '/vendor',
            ],
        );

        $assetManager = (new AssetManager($aliases, new AssetLoader($aliases)))
            ->withPublisher(new AssetPublisher($aliases));

        $renderer = (
            new DebugPageRenderer(
                new WebView(),
                $assetManager,
                new ConfigDataFactory(),
                $aliases->get('@vendor/php-forge/debug-core/resources/views'),
            )
        )->withExtensionPanels($withConsolePanel ? [new RequestPanel(), new ConsolePanel(Trace::create())] : [new RequestPanel()]);

        return new ConfigAction(
            $store,
            $renderer,
            HelperFactory::createResponseFactory(),
            HelperFactory::createStreamFactory(),
        );
    }

    private function store(string $commandLine = 'yii app:sync'): SnapshotStore
    {
        $store = new SnapshotStore("{$this->root}/snapshots", 0o700, 0o600);

        foreach (['command-2', 'command-1'] as $tag) {
            $store->writeSnapshot(
                new DebugSnapshot(
                    self::summary($tag, $commandLine),
                    [
                        'console' => ConsoleSnapshot::capture(
                            'app:sync',
                            'yii app:sync',
                            'App\\Sync',
                            [],
                            [],
                            0,
                            null,
                            '/app',
                            new CapturePolicy(),
                        )->jsonSerialize(),
                    ],
                    [],
                ),
                50,
            );
        }

        return $store;
    }

    private static function summary(string $tag, string $commandLine = 'yii app:sync'): RequestSummary
    {
        return RequestSummary::create($tag)
            ->withRequest($commandLine, 'CONSOLE', 'developer', 1_725_000_756.0)
            ->withProfiling(0.009, 1_145_324);
    }
}
