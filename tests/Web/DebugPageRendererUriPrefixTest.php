<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Web;

use PHPForge\Debug\Storage\{DebugSnapshot, RequestSummary};
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Yii3\Debug\Comparison\HistoryComparison;
use Yii3\Debug\ConfigDataFactory;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yii3\Debug\Panel\{ExtensionPanelInterface, PanelRenderInput};
use Yii3\Debug\Tests\Provider\DebugPageRendererUriPrefixProvider;
use Yii3\Debug\Tests\Support\Stubs\UrlGeneratorStub;
use Yii3\Debug\Web\{DebugPageRenderer, DebugUrlGenerator};
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\{AssetLoader, AssetManager, AssetPublisher};
use Yiisoft\Html\Html;
use Yiisoft\View\WebView;

use function dirname;
use function strlen;
use function strpos;
use function substr;
use function sys_get_temp_dir;

/**
 * Integration tests for {@see DebugPageRenderer} building every page link on the application URI prefix and declaring
 * the debugger base to the shell view.
 *
 * {@see DebugPageRendererUriPrefixProvider} for test case data providers.
 */
final class DebugPageRendererUriPrefixTest extends TestCase
{
    /**
     * @param string|null $baseUrl Value of the `@baseUrl` alias, or `null` when the application defines none.
     * @param string $expected Expected shell markup.
     */
    #[DataProviderExternal(DebugPageRendererUriPrefixProvider::class, 'debugBaseUrls')]
    public function testDeclaresTheDebuggerBaseToTheShellView(string|null $baseUrl, string $expected): void
    {
        $aliases = new Aliases(
            [
                '@assets' => sys_get_temp_dir() . '/yii3-debug-page-renderer-uri-prefix-assets',
                '@assetsUrl' => '/debug-assets',
                '@vendor' => dirname(__DIR__, 2) . '/vendor',
            ],
        );

        if ($baseUrl !== null) {
            $aliases->set('@baseUrl', $baseUrl);
        }

        $renderer = new DebugPageRenderer(
            new WebView(),
            (new AssetManager($aliases, new AssetLoader($aliases)))->withPublisher(new AssetPublisher($aliases)),
            new ConfigDataFactory(['name' => 'Test application']),
            __DIR__ . '/../Support/Fixture/shell-view',
            new ToolbarOptions(routePrefix: '/ignored'),
            new DebugUrlGenerator('/debug', null, $aliases),
        );

        self::assertSame(
            $expected,
            $this->fragment($renderer->history([], [], 'light'), '<main data-yii-debug-base-url=', '</main>'),
            'Shell view must receive the debugger base.',
        );
    }

    /**
     * @param string $page Debugger page to render: `config`, `history`, `compare`, or `extension`.
     * @param string $start Opening markup of the fragment.
     * @param string $end Closing markup of the fragment.
     * @param string $expected Expected fragment.
     */
    #[DataProviderExternal(DebugPageRendererUriPrefixProvider::class, 'links')]
    public function testLinksStartWithTheApplicationUriPrefix(
        string $page,
        string $start,
        string $end,
        string $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->fragment($this->render($page), $start, $end),
            'Link must start with the URI prefix instead of the options.',
        );
    }

    /**
     * Extracts the first rendered fragment that opens with the start marker, through the next end marker.
     *
     * @param string $html Rendered debugger page.
     * @param string $start Opening markup of the fragment.
     * @param string $end Closing markup of the fragment.
     *
     * @return string Fragment including both markers, or `''` when the page does not contain it.
     */
    private function fragment(string $html, string $start, string $end): string
    {
        $offset = strpos($html, $start);

        $closing = $offset === false ? false : strpos($html, $end, $offset);

        if ($offset === false || $closing === false) {
            return '';
        }

        return substr($html, $offset, $closing - $offset + strlen($end));
    }

    /**
     * Builds an extension panel rendering one link to the next page of its own view.
     */
    private function linkingPanel(): ExtensionPanelInterface
    {
        $panel = self::createStub(ExtensionPanelInterface::class);

        $panel
            ->method('hasContent')
            ->willReturn(true);
        $panel
            ->method('icon')
            ->willReturn('code');
        $panel
            ->method('id')
            ->willReturn('prefixed');
        $panel
            ->method('name')
            ->willReturn('Prefixed');
        $panel
            ->method('render')
            ->willReturnCallback(
                static fn(PanelRenderInput $input): string => Html::a(
                    'Next',
                    $input->context->panelUrl(queryParams: ['page' => 2]),
                    ['class' => 'prefixed-panel-link'],
                )->render(),
            );

        return $panel;
    }

    /**
     * Renders one debugger page with the route prefix `/debug` under the application URI prefix `/api`.
     *
     * @param string $page Debugger page to render: `config`, `history`, `compare`, or `extension`.
     *
     * @return string Rendered debugger page.
     */
    private function render(string $page): string
    {
        $aliases = new Aliases(
            [
                '@assets' => sys_get_temp_dir() . '/yii3-debug-page-renderer-uri-prefix-assets',
                '@assetsUrl' => '/debug-assets',
                '@vendor' => dirname(__DIR__, 2) . '/vendor',
            ],
        );
        $assetManager = (new AssetManager($aliases, new AssetLoader($aliases)))
            ->withPublisher(
                (new AssetPublisher($aliases))->withHashCallback(static fn(string $path): string => 'test'),
            );
        $renderer = (
            new DebugPageRenderer(
                new WebView(),
                $assetManager,
                new ConfigDataFactory(['name' => 'Test application']),
                $aliases->get('@vendor/php-forge/debug-core/resources/views'),
                new ToolbarOptions(routePrefix: '/ignored'),
                new DebugUrlGenerator('/debug', new UrlGeneratorStub('/api')),
            )
        )->withExtensionPanels([$this->linkingPanel()]);

        $newest = new DebugSnapshot(
            RequestSummary::create('request-1')
                ->withRequest('https://example.test/api/', 'GET', '127.0.0.1', 1_725_000_756.0)
                ->withResponse(200),
            ['config' => ['debug' => true], 'prefixed' => ['rows' => 1]],
            [],
        );
        $older = new DebugSnapshot(
            RequestSummary::create('request-2')
                ->withRequest('https://example.test/api/users', 'GET', '127.0.0.1', 1_725_000_700.0)
                ->withResponse(200),
            ['config' => ['debug' => false]],
            [],
        );

        $manifest = ['request-1' => $newest->summary, 'request-2' => $older->summary];

        return match ($page) {
            'compare' => $renderer->compare(HistoryComparison::fromSnapshots($older, $newest), $manifest, 'light'),
            'extension' => $renderer->extension($newest, 'prefixed', 'light', $manifest),
            'history' => $renderer->history($manifest, [], 'light'),
            default => $renderer->config('request-1', 'light', $manifest, $newest),
        };
    }
}
