<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Web;

use PHPForge\Debug\Storage\{DebugSnapshot, PanelFailure, RequestSummary, SnapshotStore};
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii3\Debug\ConfigDataFactory;
use Yii3\Debug\Panel\{ProviderPanel, RequestPanel};
use Yii3\Debug\Tests\Support\Stubs\Cache\CachePanel;
use Yii3\Debug\Tests\Support\TemporaryDirectory;
use Yii3\Debug\Web\DebugPageRenderer;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\{AssetLoader, AssetManager, AssetPublisher};
use Yiisoft\View\WebView;

use function dirname;

/**
 * Unit tests for the sidebar navigator of {@see DebugPageRenderer} linking neighbor captures that may lack a panel.
 */
final class DebugPageRendererNavigationTest extends TestCase
{
    private string $root = '';
    private SnapshotStore $store;

    public function testConfigurationAndRequestLinksKeepTheirPanels(): void
    {
        $manifest = $this->manifest();

        $config = $this->renderer($this->store)->config('current', 'light', $manifest);
        $request = $this->renderer($this->store)->extension(
            new DebugSnapshot(self::summary('current'), ['request' => []], []),
            'request',
            'light',
            $manifest,
        );

        foreach (['newest', 'newer', 'older', 'oldest'] as $tag) {
            self::assertStringContainsString(
                "href=\"/debug/view?tag={$tag}&amp;panel=config\"",
                $config,
                "Configuration must stay open on '{$tag}'.",
            );
            self::assertStringContainsString(
                "href=\"/debug/view?tag={$tag}&amp;panel=auto\"",
                $request,
                "Request must give way to the automatic panel on '{$tag}'.",
            );
        }
    }

    public function testLinksOpenTheAutomaticPanelOfACaptureLackingTheCurrentOne(): void
    {
        $manifest = $this->manifest();

        $html = $this->renderer($this->store)->extension(
            new DebugSnapshot(self::summary('current'), ['cache' => ['operations' => []]], []),
            'cache',
            'light',
            $manifest,
        );

        self::assertStringContainsString(
            'href="/debug/view?tag=newest&amp;panel=auto"',
            $html,
            'A capture without the panel must open its automatic panel.',
        );
        self::assertStringContainsString(
            'href="/debug/view?tag=newer&amp;panel=cache"',
            $html,
            'A capture holding the panel must keep it open.',
        );
        self::assertStringContainsString(
            'href="/debug/view?tag=older&amp;panel=cache"',
            $html,
            'A capture holding a failure of the panel must keep it open.',
        );
        self::assertStringContainsString(
            'href="/debug/view?tag=oldest&amp;panel=auto"',
            $html,
            'A capture no longer stored must open its automatic panel.',
        );
    }

    public function testLinksWithoutAStoreKeepTheCurrentPanel(): void
    {
        $manifest = $this->manifest();

        $html = $this->renderer(null)->extension(
            new DebugSnapshot(self::summary('current'), ['cache' => ['operations' => []]], []),
            'cache',
            'light',
            $manifest,
        );

        foreach (['newest', 'newer', 'older', 'oldest'] as $tag) {
            self::assertStringContainsString(
                "href=\"/debug/view?tag={$tag}&amp;panel=cache\"",
                $html,
                "Panel must stay open on '{$tag}'.",
            );
        }
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-navigation-');
        $this->store = new SnapshotStore("{$this->root}/snapshots", 0o700, 0o600);

        $captures = [
            'older' => [
                [],
                ['cache' => PanelFailure::fromThrowable(PanelFailure::CAPTURE, new RuntimeException('Broken.'))],
            ],
            'current' => [
                ['cache' => ['operations' => []]],
                [],
            ],
            'newer' => [
                ['cache' => ['operations' => []]],
                [],
            ],
            'newest' => [
                ['request' => []],
                [],
            ],
        ];

        foreach ($captures as $tag => [$panels, $failures]) {
            $this->store->writeSnapshot(new DebugSnapshot(self::summary($tag), $panels, $failures), 50);
        }
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    /**
     * Returns the neighbors newest first; `oldest` is listed although its capture is no longer stored.
     *
     * @return array<string, RequestSummary>
     */
    private function manifest(): array
    {
        $manifest = [];

        foreach (['newest', 'newer', 'current', 'older', 'oldest'] as $tag) {
            $manifest[$tag] = self::summary($tag);
        }

        return $manifest;
    }

    private function renderer(SnapshotStore|null $store): DebugPageRenderer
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

        return (
            new DebugPageRenderer(
                new WebView(),
                $assetManager,
                new ConfigDataFactory(),
                $aliases->get('@vendor/php-forge/debug-core/resources/views'),
                store: $store,
            )
        )->withExtensionPanels([new RequestPanel(), new ProviderPanel(new CachePanel())]);
    }

    private static function summary(string $tag): RequestSummary
    {
        return RequestSummary::create($tag)->withRequest("/{$tag}", 'GET', '127.0.0.1', 1_725_000_756.0);
    }
}
