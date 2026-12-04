<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Panel;

use PHPForge\Debug\Helper\Trace;
use PHPForge\Debug\Panel\Log\LogSnapshot;
use PHPForge\Debug\Panel\PanelRenderContext;
use PHPForge\Debug\Storage\HydrationException;
use PHPForge\Debug\Toolbar\ToolbarItem;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Yii3\Debug\Panel\LogPanel;
use Yii3\Debug\Tests\Provider\LogPanelProvider;
use Yii3\Debug\Tests\Support\HelperFactory;
use Yii3\Debug\Web\DebugUrlGenerator;

use function array_map;
use function html_entity_decode;
use function intval;
use function preg_match_all;
use function str_replace;
use function substr_count;

/**
 * Unit tests for the built-in Logs grid, query controls, and toolbar metrics.
 */
final class LogPanelTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $filters
     * @param list<string> $remainingQueries
     */
    #[DataProviderExternal(LogPanelProvider::class, 'filterRemoval')]
    public function testFilterRemovalPreservesNavigationFromNormalizedInput(array $filters, array $remainingQueries): void
    {
        $html = (new LogPanel(Trace::create()))
            ->render(HelperFactory::createPanelRenderInput(
                self::payload(),
                self::context(
                    [
                        'Log' => $filters,
                        'sort' => '-time',
                        'per-page' => 'all',
                        'page' => '9',
                        'yii_debug_theme' => 'dark',
                        'return' => 'overview & details',
                        'Other' => ['key' => 'value'],
                    ],
                ),
            ));

        preg_match_all('/<a class="yii-debug-active-filter(?:-pill|s-clear)" href="([^"]+)"/', $html, $matches);

        self::assertSame(
            array_map(
                static fn(string $query): string => '/debug/view?tag=request-1&panel=log&' . $query
                    . 'sort=-time&per-page=all&yii_debug_theme=dark&return=overview%20%26%20details&Other%5Bkey%5D=value',
                $remainingQueries,
            ),
            array_map(html_entity_decode(...), $matches[1]),
            'Each pill and Clear all must remove only the targeted normalized filters and page, preserving navigation.',
        );
    }

    public function testMalformedPayloadRetainsTheNativeHydrationFailure(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage(
            'Invalid debug snapshot',
        );

        (new LogPanel(Trace::create()))->render(
            HelperFactory::createPanelRenderInput(['entries' => 'invalid'], self::context([])),
        );
    }

    public function testMetadataVisibilityAndInterfacesIdentifyTheBuiltInPanel(): void
    {
        $panel = new LogPanel(Trace::create());

        self::assertSame(
            'log',
            $panel->id(),
            "Stable panel ID must be 'log'.",
        );
        self::assertSame(
            'Logs',
            $panel->name(),
            "Panel name must be 'Logs'.",
        );
        self::assertSame(
            'logs',
            $panel->icon(),
            "Panel icon must be 'logs'.",
        );
        self::assertFalse(
            $panel->hasContent([]),
            'An absent capture must stay hidden.',
        );
        self::assertTrue(
            $panel->hasContent(['entries' => []]),
            'A valid empty capture must remain discoverable so its empty state can render.',
        );
    }

    /**
     * @param array<string, mixed> $query
     * @param list<int> $expectedIds
     */
    #[DataProviderExternal(LogPanelProvider::class, 'pages')]
    public function testPaginationUsesFilteredRowsAndPreservesNavigation(array $query, array $expectedIds, string $summary): void
    {
        $html = (new LogPanel(Trace::create()))->render(HelperFactory::createPanelRenderInput(
            self::payload(),
            self::context($query + ['yii_debug_theme' => 'dark', 'return' => 'overview']),
        ));

        preg_match_all('/id="log-(\d+)"/', $html, $matches);

        self::assertSame(
            $expectedIds,
            array_map(intval(...), $matches[1]),
            'Only the effective filtered page must render.',
        );
        self::assertStringContainsString(
            $summary,
            $html,
            'The footer must report the effective filtered window.',
        );
        self::assertStringContainsString(
            'yii_debug_theme=dark&amp;return=overview',
            $html,
            'Navigation must retain the theme and unrelated context.',
        );
    }

    public function testRenderExplainsWhenNoMessagesMatch(): void
    {
        $html = (new LogPanel(Trace::create()))->render(HelperFactory::createPanelRenderInput(
            self::payload(),
            self::context(['Log' => ['message' => 'missing'], 'per-page' => '10']),
        ));

        self::assertStringContainsString(
            'No log messages match the active filters',
            $html,
            'A nonempty capture filtered to zero must explain why no messages are shown.',
        );
        self::assertStringContainsString(
            '>Clear all</a>',
            $html,
            'A filtered-empty result must provide a direct reset action.',
        );
        self::assertStringNotContainsString(
            'yii-debug-grid-log',
            $html,
            'A filtered-empty result must not render a misleading empty table.',
        );
    }

    public function testRenderFiltersRowsAndKeepsSummaryCountsUnfiltered(): void
    {
        $html = (new LogPanel(Trace::create()))->render(HelperFactory::createPanelRenderInput(
            self::payload(),
            self::context(
                [
                    'Log' => ['level' => '1'],
                    'sort' => '-message',
                    'per-page' => '25',
                    'page' => '2',
                    'yii_debug_theme' => 'dark',
                    'return' => 'overview',
                ],
            ),
        ));

        self::assertSame(
            1,
            substr_count($html, 'database went away'),
            'The matching error row must remain visible once.',
        );
        self::assertStringNotContainsString(
            'slow query detected',
            $html,
            'A warning row must be removed by the exact level filter.',
        );
        self::assertStringNotContainsString(
            'request started',
            $html,
            'An info row must be removed by the exact level filter.',
        );
        self::assertStringNotContainsString(
            'framework bootstrap',
            $html,
            'A trace row must be removed by the exact level filter.',
        );
        self::assertStringContainsString(
            '<span><strong>4</strong> messages</span>',
            $html,
            'The message summary must describe the unfiltered capture.',
        );
        self::assertStringContainsString(
            'class="yii-debug-grid-summary-stat-danger"',
            $html,
            'The unfiltered error count must remain visible.',
        );
        self::assertStringContainsString(
            '<strong>1</strong> errors</a>',
            $html,
            'The unfiltered error count must remain visible.',
        );
        self::assertStringContainsString(
            'class="yii-debug-grid-summary-stat-warn"',
            $html,
            'The unfiltered warning count must remain visible.',
        );
        self::assertStringContainsString(
            '<strong>1</strong> warnings</a>',
            $html,
            'The unfiltered warning count must remain visible.',
        );
        self::assertStringContainsString(
            'class="yii-debug-grid-summary-stat-info"',
            $html,
            'The unfiltered info count must remain visible.',
        );
        self::assertStringContainsString(
            '<strong>1</strong> info</a>',
            $html,
            'The info count must remain visible.',
        );
        self::assertStringContainsString(
            'class="yii-debug-grid-summary-stat-trace"',
            $html,
            'The unfiltered trace count must remain visible.',
        );
        self::assertStringContainsString(
            '<strong>1</strong> trace</a>',
            $html,
            'The trace count must remain visible.',
        );
        self::assertStringContainsString(
            'href="/debug/view?tag=request-1&amp;panel=log&amp;Log%5Blevel%5D=2&amp;sort=-message&amp;per-page=25&amp;yii_debug_theme=dark&amp;return=overview"',
            $html,
            'A warning summary link must select that level, reset pagination, and preserve unrelated query state.',
        );
        self::assertStringContainsString(
            'title="Show only warning log messages" aria-label="1 warnings; filter log messages by warning level"',
            $html,
            'Level summary links must explain their filtering action to every user.',
        );
        self::assertStringContainsString(
            'href="/debug/view?tag=request-1&amp;panel=log&amp;Log%5Blevel%5D=8&amp;sort=-message&amp;per-page=25&amp;yii_debug_theme=dark&amp;return=overview"',
            $html,
            'The trace summary link must select that level, reset pagination, and preserve unrelated query state.',
        );
        self::assertStringContainsString(
            'title="Show only trace log messages" aria-label="1 trace; filter log messages by trace level"',
            $html,
            'The trace summary link must explain its filtering action to every user.',
        );
        self::assertStringContainsString(
            '<option value="25" selected>',
            $html,
            'The page-size selector must restore the active size.',
        );
        self::assertSame(
            1,
            substr_count($html, 'class="yii-debug-active-filters"'),
            'The active filter banner must render exactly once.',
        );
        self::assertStringContainsString(
            'href="/debug/view?tag=request-1&amp;panel=log&amp;sort=-message&amp;per-page=25&amp;yii_debug_theme=dark&amp;return=overview"',
            $html,
            'Removing the only filter must preserve sort, page size, and theme while resetting the page.',
        );
        self::assertStringContainsString(
            'name="Log[level]" aria-label="Filter by Level"',
            $html,
            'The level control must use the shared Log query group.',
        );
        self::assertStringContainsString(
            '<option value="1" selected>',
            $html,
            'The level control must restore the exact active value.',
        );
        self::assertStringContainsString(
            'name="Log[category]"',
            $html,
            'The category control must use the shared Log query group.',
        );
        self::assertStringContainsString(
            'name="Log[message]"',
            $html,
            'The message control must use the shared Log query group.',
        );
    }
    public function testRenderMatchesTheYii2LogGridColumnsAndEscapesCapturedData(): void
    {
        $payload = LogSnapshot::capture(
            [
                [
                    '<script>alert(1)</script>',
                    4,
                    'Yii3\\Application::run',
                    1.0,
                    [['file' => '/tmp/<trace>.php', 'line' => 12]],
                    1024,
                ],
            ],
        )->jsonSerialize();

        $html = (new LogPanel(Trace::create()))->render(
            HelperFactory::createPanelRenderInput($payload, self::context([])),
        );

        foreach (['#', 'Time', 'Delta', 'Level', 'Category', 'Message'] as $heading) {
            self::assertStringContainsString(
                $heading,
                $html,
                "The grid must render the {$heading} column.",
            );
        }

        self::assertStringContainsString(
            '<span><strong>1</strong> messages</span>',
            $html,
            'The summary must report the unfiltered captured total.',
        );
        self::assertStringContainsString(
            'id="log-1" class="yii-debug-row-info"',
            $html,
            'Rows must retain the shared severity class and stable anchor.',
        );
        self::assertStringContainsString(
            '&lt;script&gt;alert(1)&lt;/script&gt;',
            $html,
            'Captured messages must remain inspectable after escaping.',
        );
        self::assertStringContainsString(
            '/tmp/&lt;trace&gt;.php:12',
            $html,
            'Captured trace lines must be escaped before trusted renderer composition.',
        );
        self::assertStringContainsString(
            'href="ide://open?url=file:///tmp/&lt;trace&gt;.php&amp;line=12"',
            $html,
            'Captured source locations must use the same IDE deep links as the Yii2 Logs panel.',
        );
        self::assertStringNotContainsString(
            '<script>alert(1)</script>',
            $html,
            'Captured messages must never render executable HTML.',
        );
        self::assertStringContainsString(
            'name="Log[level]"',
            $html,
            'The grid must expose the level filter control.',
        );
    }

    public function testRenderOffersEverySeverityInTheLevelFilter(): void
    {
        self::assertStringContainsString(
            <<<HTML
            <select class="yii-debug-select" name="Log[level]" aria-label="Filter by Level">
            <option selected>
            </option>
            <option value="8">
            Trace
            </option>
            <option value="4">
            Info
            </option>
            <option value="2">
            Warning
            </option>
            <option value="1">
            Error
            </option>
            </select>
            HTML,
            (new LogPanel(Trace::create()))->render(
                HelperFactory::createPanelRenderInput(self::payload(), self::context([])),
            ),
            'Options: trace, info, warning, and error, in that order.',
        );
    }

    public function testRenderOrdersRowsByEverySortableAttribute(): void
    {
        $panel = new LogPanel(Trace::create());

        $byCategory = $panel->render(
            HelperFactory::createPanelRenderInput(self::payload(), self::context(['sort' => 'category'])),
        );
        $byDelta = $panel->render(
            HelperFactory::createPanelRenderInput(self::payload(), self::context(['sort' => '-timeSincePrevious'])),
        );

        self::assertSame(
            ['2', '3', '1', '4'],
            self::entryIds($byCategory),
            'Ascending category order must group `app.db` first and break ties by capture order.',
        );
        self::assertSame(
            ['2', '3', '4', '1'],
            self::entryIds($byDelta),
            'The delta header must order the largest gap first.',
        );
    }

    public function testRenderPaginatesSortsAndPreservesFilterStateInLinks(): void
    {
        $payload = LogSnapshot::capture(
            [
                ['Alpha', 4, 'application', 1.0, []],
                ['Charlie', 4, 'application', 2.0, []],
                ['Bravo', 4, 'application', 3.0, []],
            ],
        )->jsonSerialize();

        $html = (new LogPanel(Trace::create()))->render(HelperFactory::createPanelRenderInput(
            $payload,
            self::context(
                [
                    'Log' => ['category' => 'app'],
                    'sort' => '-message',
                    'per-page' => '1',
                    'page' => '2',
                    'yii_debug_theme' => 'light',
                ],
            ),
        ));

        self::assertStringContainsString(
            'Bravo',
            $html,
            'Descending message sort page two must show the middle row.',
        );
        self::assertStringNotContainsString(
            '>Alpha<',
            $html,
            'The first sorted page must not leak into page two.',
        );
        self::assertStringNotContainsString(
            '>Charlie<',
            $html,
            'The third sorted page must not leak into page two.',
        );
        self::assertStringContainsString(
            'Showing 2-2 of 3 items.',
            $html,
            'The footer must report the filtered pagination window.',
        );
        self::assertStringContainsString(
            'class="yii-debug-pager-item is-active"',
            $html,
            'The effective page must remain marked active.',
        );
        self::assertStringContainsString(
            'Log%5Bcategory%5D=app&amp;sort=-message&amp;per-page=1&amp;page=3&amp;yii_debug_theme=light',
            $html,
            'Pager URLs must preserve filters, sorting, page size, and theme.',
        );
        self::assertStringContainsString(
            'Log%5Bcategory%5D=app&amp;sort=message&amp;per-page=1&amp;yii_debug_theme=light',
            $html,
            'The active descending sort link must toggle ascending and reset pagination.',
        );
        self::assertStringContainsString(
            'Log%5Bcategory%5D=app&amp;sort=-timeSincePrevious&amp;per-page=1&amp;yii_debug_theme=light',
            $html,
            'The elapsed-time sort link must initially select descending order like the Yii2 grid.',
        );
    }

    /**
     * @param array<array-key, mixed> $query
     * @param non-empty-string $expectedPrefix
     */
    #[DataProviderExternal(LogPanelProvider::class, 'headingStates')]
    public function testRenderPlacesTheHeadingAboveTheSummaryAndTheResults(array $query, string $expectedPrefix): void
    {
        self::assertStringStartsWith(
            $expectedPrefix,
            (new LogPanel(Trace::create()))->render(
                HelperFactory::createPanelRenderInput(self::payload(), self::context($query)),
            ),
            'Order: heading, summary, then the results.',
        );
    }

    public function testRenderShowsTheCapturedContextUnderTheMessage(): void
    {
        $payload = LogSnapshot::capture(
            [
                ['request started', 4, 'application', 1.0, [], 1024, ['<user>' => '<b>admin</b>']],
                ['plain message', 4, 'application', 2.0, [], 1024],
            ],
        )->jsonSerialize();

        $html = (new LogPanel(Trace::create()))->render(
            HelperFactory::createPanelRenderInput($payload, self::context([])),
        );

        self::assertSame(
            1,
            substr_count($html, '<dl class="yii-debug-log-context">'),
            'Only the row with a context must render the disclosure.',
        );
        self::assertStringContainsString(
            'Context · 1',
            $html,
            'Disclosure summary must count the context keys.',
        );
        self::assertStringContainsString(
            <<<'HTML'
            <dl class="yii-debug-log-context">
            <dt>
            &lt;user&gt;
            </dt><dd>
            <span class="yii-debug-log-dump-value yii-debug-log-dump-value-string" title="12 bytes">"&lt;b&gt;admin&lt;/b&gt;"</span>
            </dd>
            </dl>
            HTML,
            $html,
            'Context keys and values must be escaped.',
        );
    }

    public function testRenderShowsTheDedicatedEmptyCaptureState(): void
    {
        self::assertSame(
            <<<'HTML'
            <h1 class="yii-debug-sr-only">
            Log Messages
            </h1><div class="yii-debug-empty-state">
            <h2>
            No log messages captured
            </h2><p>
            This request did not emit log messages through the debug log target.
            </p>
            </div>
            HTML,
            (new LogPanel(Trace::create()))->render(
                HelperFactory::createPanelRenderInput(['entries' => []], self::context([])),
            ),
            'A valid capture without messages must render the complete guidance state.',
        );
    }

    /**
     * @param list<int> $expectedIds
     */
    #[DataProviderExternal(LogPanelProvider::class, 'sorting')]
    public function testSortingRetainsNumericComparisonsAndCaptureIdTies(string $sort, array $expectedIds): void
    {
        $payload = LogSnapshot::capture(
            [
                ['Same', 1, 'app', 2.0, []],
                ['same', 4, 'app', 10.0, []],
                ['Same', 8, 'app', 10.0, []],
                ['same', 2, 'app', 100.0, []],
            ],
        )->jsonSerialize();

        $html = (new LogPanel(Trace::create()))
            ->render(
                HelperFactory::createPanelRenderInput($payload, self::context(['sort' => $sort, 'per-page' => 'all'])),
            );

        preg_match_all('/id="log-(\d+)"/', $html, $matches);

        self::assertSame(
            $expectedIds,
            array_map(intval(...), $matches[1]),
            'Sorting must compare numeric values numerically and retain ascending IDs for equal values.',
        );
    }

    /**
     * @param array<array-key, mixed> $query
     */
    #[DataProviderExternal(LogPanelProvider::class, 'summaryLinks')]
    public function testSummaryLinksReplaceFiltersAndPreserveQueryOrder(array $query, string $expectedQuery): void
    {
        $html = (new LogPanel(Trace::create()))
            ->render(HelperFactory::createPanelRenderInput(self::payload(), self::context($query)));

        preg_match_all('/<a class="yii-debug-grid-summary-stat-[^"]+" href="([^"]+)"/', $html, $matches);

        self::assertSame(
            array_map(
                static fn(string $level): string => '/debug/view?tag=request-1&panel=log&'
                    . str_replace('{level}', $level, $expectedQuery),
                ['1', '2', '4', '8'],
            ),
            array_map(html_entity_decode(...), $matches[1]),
            'Every severity shortcut must replace the complete Log group, reset page, and preserve exact query order.',
        );
    }

    public function testToolbarItemsMatchTheTotalErrorAndWarningContracts(): void
    {
        $panel = new LogPanel(Trace::create());

        self::assertSame(
            [['value' => '0', 'status' => 'default', 'id' => 'total']],
            array_map(
                static fn(ToolbarItem $item): array => $item->jsonSerialize(),
                $panel->toolbarItems(['entries' => []]),
            ),
            'An empty capture must keep the Logs toolbar accessible with a zero count.',
        );
        self::assertSame(
            [
                ['value' => '4', 'status' => 'default', 'id' => 'total'],
                ['label' => 'Errors', 'value' => '1', 'status' => 'danger', 'id' => 'errors'],
                ['label' => 'Warnings', 'value' => '1', 'status' => 'warning', 'id' => 'warnings'],
            ],
            array_map(
                static fn(ToolbarItem $item): array => $item->jsonSerialize(),
                $panel->toolbarItems(self::payload()),
            ),
            'Toolbar metrics must expose stable IDs and Yii2-compatible labels, counts, and statuses.',
        );
    }

    /**
     * @param array<array-key, mixed> $queryParams
     */
    private static function context(array $queryParams): PanelRenderContext
    {
        return new PanelRenderContext(
            'request-1',
            'log',
            $queryParams,
            'light',
            new DebugUrlGenerator(),
        );
    }

    /**
     * Returns the captured entry identifiers in the order the grid rendered their rows.
     *
     * @return list<string>
     */
    private static function entryIds(string $html): array
    {
        preg_match_all('/<tr id="log-(\d+)"/', $html, $matches);

        return $matches[1];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(): array
    {
        return LogSnapshot::capture(
            [
                ['request started', 4, 'application', 1.0, [], 1024],
                ['slow query detected', 2, 'app.db', 2.0, [], 2048],
                ['database went away', 1, 'app.db', 3.0, [], 4096],
                ['framework bootstrap', 8, 'framework', 4.0, [], 8192],
            ],
        )->jsonSerialize();
    }
}
