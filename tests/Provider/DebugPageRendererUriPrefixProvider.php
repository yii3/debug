<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Web\DebugPageRendererUriPrefixTest} test cases.
 */
final class DebugPageRendererUriPrefixProvider
{
    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function debugBaseUrls(): iterable
    {
        yield 'route prefix at the host root' => [
            null,
            <<<HTML
            <main data-yii-debug-base-url="/debug"></main>
            HTML,
        ];
        yield 'route prefix under the application base' => [
            '/api',
            <<<HTML
            <main data-yii-debug-base-url="/api/debug"></main>
            HTML,
        ];
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function links(): iterable
    {
        yield 'shell history chip' => [
            'config',
            '<a class="yii-debug-brand-chip yii-debug-brand-chip-yii"',
            '>',
            <<<HTML
            <a class="yii-debug-brand-chip yii-debug-brand-chip-yii" href="/api/debug">
            HTML,
        ];
        yield 'shell configuration chip' => [
            'config',
            '<a class="yii-debug-brand-chip yii-debug-brand-chip-config"',
            '>',
            <<<HTML
            <a class="yii-debug-brand-chip yii-debug-brand-chip-config" href="/api/debug/view?tag=request-1&amp;panel=config" title="Open configuration" aria-label="Open configuration">
            HTML,
        ];
        yield 'sidebar history entry' => [
            'config',
            '<a class="yii-debug-nav-link"',
            '>',
            <<<HTML
            <a class="yii-debug-nav-link" href="/api/debug?cursor=request-1" title="View request history">
            HTML,
        ];
        yield 'sidebar navigator' => [
            'config',
            '<a class="yii-debug-btn yii-debug-btn-ghost yii-debug-btn-icon"',
            '>',
            <<<HTML
            <a class="yii-debug-btn yii-debug-btn-ghost yii-debug-btn-icon" href="/api/debug/view?tag=request-2&amp;panel=config" title="Older request" aria-label="Older captured request">
            HTML,
        ];
        yield 'configuration phpinfo link' => [
            'config',
            '</section><p>',
            '</p>',
            <<<HTML
            </section><p>
            <a href="/api/debug/php-info">View full phpinfo</a>
            </p>
            HTML,
        ];
        yield 'history grid capture link' => [
            'history',
            '<a class="yii-debug-tag-link"',
            '>',
            <<<HTML
            <a class="yii-debug-tag-link" href="/api/debug/view?tag=request-1&amp;panel=auto">
            HTML,
        ];
        yield 'history comparison form' => [
            'history',
            '<form class="yii-debug-compare-form"',
            '>',
            <<<HTML
            <form class="yii-debug-compare-form" action="/api/debug/compare" method="get">
            HTML,
        ];
        yield 'comparison capture link' => [
            'compare',
            '<a class="yii-debug-readout-value"',
            '>',
            <<<HTML
            <a class="yii-debug-readout-value" href="/api/debug/view?tag=request-2&amp;panel=config">
            HTML,
        ];
        yield 'extension panel URL' => [
            'extension',
            '<a class="prefixed-panel-link"',
            '</a>',
            <<<HTML
            <a class="prefixed-panel-link" href="/api/debug/view?tag=request-1&amp;panel=prefixed&amp;page=2">Next</a>
            HTML,
        ];
    }
}
