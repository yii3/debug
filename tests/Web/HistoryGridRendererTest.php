<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Web;

use PHPForge\Debug\Helper\Trace;
use PHPForge\Debug\Storage\RequestSummary;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Yii3\Debug\Db\DbExplain;
use Yii3\Debug\Panel\DbPanel;
use Yii3\Debug\Tests\Provider\HistoryGridRendererProvider;
use Yii3\Debug\Web\{DebugUrlGenerator, HistoryGridRenderer};

use function preg_match_all;
use function str_replace;
use function substr_count;

/**
 * Tests accessible History controls and stable sorting before pagination.
 *
 * {@see HistoryGridRendererProvider} for sort attribute and malformed query cases.
 */
final class HistoryGridRendererTest extends TestCase
{
    public function testConsoleFilterNarrowsTheGridToConsoleRunsOrWebRequests(): void
    {
        $summaries = [
            'console' => RequestSummary::create('console')
                ->withRequest('yii app:sync', 'CONSOLE', 'developer', 2.0),
            'web' => RequestSummary::create('web')
                ->withRequest('/login', 'GET', '127.0.0.1', 1.0)
                ->withResponse(200),
        ];

        self::assertSame(
            [
                ['console'],
                ['web'],
            ],
            [
                self::tags(HistoryGridRenderer::render($summaries, ['Debug' => ['console' => '1']], '/debug')),
                self::tags(HistoryGridRenderer::render($summaries, ['Debug' => ['console' => '0']], '/debug')),
            ],
            'Console filter must split console runs from web requests.',
        );
    }

    public function testConsoleRunsAreMarkedInTheirOwnColumn(): void
    {
        $summaries = [
            'console' => RequestSummary::create('console')
                ->withRequest('yii app:sync', 'CONSOLE', 'developer', 2.0),
            'web' => RequestSummary::create('web')
                ->withRequest('/login', 'GET', '127.0.0.1', 1.0)
                ->withResponse(200),
        ];

        $html = self::flat(HistoryGridRenderer::render($summaries, ['per-page' => 'all'], '/debug'));

        self::assertStringContainsString(
            '<td class="yii-debug-col-num"></td>'
            . '<td class="yii-debug-col-status yii-debug-col-num">'
            . '<span class="yii-debug-badge yii-debug-status-2xx">0</span></td>'
            . '<td class="yii-debug-col-num">No</td>'
            . '<td class="yii-debug-col-num"><span class="yii-debug-badge yii-debug-badge-info">Yes</span></td>',
            $html,
            'Console row must leave Method empty and wear the Console badge.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-num"><span class="yii-debug-method yii-debug-verb-get">GET</span></td>'
            . '<td class="yii-debug-col-status yii-debug-col-num">'
            . '<span class="yii-debug-badge yii-debug-status-2xx">200</span></td>'
            . '<td class="yii-debug-col-num">No</td>'
            . '<td class="yii-debug-col-num">No</td>',
            $html,
            'Web row must keep its verb and read No under Console.',
        );
        self::assertStringContainsString(
            '<th scope="col" style="width: 86px; padding-inline: 6px; text-align: center;">'
            . '<a href="/debug?per-page=all&amp;sort=method">Method</a></th>'
            . '<th scope="col" style="text-align: center;" class="yii-debug-col-status">'
            . '<a href="/debug?per-page=all&amp;sort=statusCode">Status</a></th>'
            . '<th scope="col" style="width: 60px; padding-inline: 6px; text-align: center;">'
            . '<a href="/debug?per-page=all&amp;sort=ajax">AJAX</a></th>'
            . '<th scope="col" style="width: 66px; padding-inline: 6px; text-align: center;">Console</th>',
            $html,
            'Centered Method, Status, AJAX, and Console headers must follow one another.',
        );
        self::assertStringContainsString(
            '<td style="padding-inline: 3px;" class="yii-debug-col-num">'
            . '<select class="yii-debug-select" name="Debug[method]" aria-label="Filter by Method">'
            . '<option selected></option><option value="GET">GET</option><option value="POST">POST</option>'
            . '<option value="PUT">PUT</option><option value="PATCH">PATCH</option>'
            . '<option value="DELETE">DELETE</option><option value="HEAD">HEAD</option>'
            . '<option value="OPTIONS">OPTIONS</option></select></td>',
            $html,
            'Method filter must list HTTP verbs only.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-status yii-debug-col-num">'
            . '<input class="yii-debug-input" name="Debug[statusCode]" type="text" aria-label="Filter by Status"></td>'
            . '<td style="padding-inline: 3px;" class="yii-debug-col-num">'
            . '<select class="yii-debug-select" name="Debug[ajax]" aria-label="Filter by AJAX">'
            . '<option selected></option><option value="0">No</option><option value="1">Yes</option></select></td>'
            . '<td style="padding-inline: 3px;" class="yii-debug-col-num">'
            . '<select class="yii-debug-select" name="Debug[console]" aria-label="Filter by Console">'
            . '<option selected></option><option value="0">No</option><option value="1">Yes</option></select></td>',
            $html,
            'Console filter must follow the AJAX filter in the same style.',
        );
    }

    public function testConsoleRunsShowTheirExitCodeAndFlagFailures(): void
    {
        $summaries = [
            'failed' => RequestSummary::create('failed')
                ->withRequest('yii app:import', 'CONSOLE', 'developer', 3.0)
                ->withResponse(1),
            'succeeded' => RequestSummary::create('succeeded')
                ->withRequest('yii app:sync', 'CONSOLE', 'developer', 2.0),
            'redirected' => RequestSummary::create('redirected')
                ->withRequest('/login', 'GET', '127.0.0.1', 1.0)
                ->withResponse(302),
        ];

        $html = HistoryGridRenderer::render($summaries, ['per-page' => 'all'], '/debug');

        preg_match_all('/<td class="yii-debug-col-status yii-debug-col-num">(<span.*?)<\/td>/', $html, $cells);

        self::assertSame(
            [
                '<span class="yii-debug-badge yii-debug-status-5xx">1</span>',
                '<span class="yii-debug-badge yii-debug-status-2xx">0</span>',
                '<span class="yii-debug-badge yii-debug-status-3xx">302</span>',
            ],
            $cells[1],
            'Console runs must show their exit code as success or danger, requests their status class.',
        );
        self::assertSame(
            ['failed'],
            self::criticalTags($html),
            'Only a non-zero exit code must flag a console row.',
        );
    }

    public function testConsoleVerbOfAWebRequestKeepsItAWebRequest(): void
    {
        $summaries = [
            'absolute-url' => RequestSummary::create('absolute-url')
                ->withRequest('https://example.test/?_method=CONSOLE', 'CONSOLE', '127.0.0.1', 2.0)
                ->withResponse(405),
            'absolute-path' => RequestSummary::create('absolute-path')
                ->withRequest('/site/index', 'CONSOLE', '127.0.0.1', 1.0)
                ->withResponse(200),
        ];

        $html = self::flat(HistoryGridRenderer::render($summaries, ['per-page' => 'all'], '/debug'));

        foreach (['405' => '4xx', '200' => '2xx'] as $code => $class) {
            self::assertStringContainsString(
                '<td class="yii-debug-col-num"><span class="yii-debug-method yii-debug-verb-other">CONSOLE</span></td>'
                . '<td class="yii-debug-col-status yii-debug-col-num">'
                . "<span class=\"yii-debug-badge yii-debug-status-{$class}\">{$code}</span></td>"
                . '<td class="yii-debug-col-num">No</td>'
                . '<td class="yii-debug-col-num">No</td>',
                $html,
                "Row must keep its verb, its HTTP status '{$code}' and read No under Console.",
            );
        }

        self::assertSame(
            [
                [],
                [
                    'absolute-url',
                    'absolute-path',
                ],
            ],
            [
                self::tags(HistoryGridRenderer::render($summaries, ['Debug' => ['console' => '1']], '/debug')),
                self::tags(HistoryGridRenderer::render($summaries, ['Debug' => ['console' => '0']], '/debug')),
            ],
            'Console filter must list both rows as web requests.',
        );
    }

    public function testFiltersAndCurrentPageHaveAccessibleNames(): void
    {
        $html = HistoryGridRenderer::render(
            $this->summaries(),
            ['per-page' => '1', 'page' => '2'],
            '/debug',
        );

        preg_match_all('/aria-label="Filter by ([^"]+)"/', $html, $matches);

        self::assertSame(
            [
                'ID',
                'IP',
                'Mail count',
                'Method',
                'Status',
                'AJAX',
                'Console',
                'URL',
            ],
            $matches[1],
            'Every History filter must expose an accessible name.',
        );
        self::assertStringContainsString(
            '<nav aria-label="Pagination">',
            $html,
            'Paging must expose a navigation landmark.',
        );
        self::assertSame(
            1,
            substr_count($html, 'aria-current="page"'),
            'Only the current page may be announced as current.',
        );
        self::assertMatchesRegularExpression(
            '/<a[^>]*aria-label="Page 2"[^>]*aria-current="page"/',
            $html,
            'The second page must be announced as current.',
        );
    }

    public function testMailColumnCountsStoredMessagesAndFiltersAndSortsTheCapturedRequests(): void
    {
        $summaries = [
            'none' => RequestSummary::create('none')
                ->withRequest('/none', 'GET', '', 3.0),
            'two' => RequestSummary::create('two')
                ->withRequest('/two', 'POST', '', 2.0)
                ->withMail(2, ['first.eml', 'second.eml']),
            'one' => RequestSummary::create('one')
                ->withRequest('/one', 'POST', '', 1.0)
                ->withMail(1, ['only.eml']),
        ];

        $html = HistoryGridRenderer::render($summaries, ['per-page' => 'all'], '/debug');

        self::assertStringContainsString(
            '<th scope="col" class="yii-debug-col-num yii-debug-col-mail">'
            . '<a href="/debug?per-page=all&amp;sort=mailCount">Mail</a></th>',
            $html,
            'Header must be sortable and styled like the Yii2 column.',
        );
        self::assertStringContainsString(
            '<td class="yii-debug-col-num yii-debug-col-mail">2</td>',
            $html,
            'Cell must show the stored message count.',
        );
        self::assertStringContainsString(
            'name="Debug[mailCount]" type="text" aria-label="Filter by Mail count"',
            $html,
            'Column must expose a named filter.',
        );
        self::assertSame(
            [
                'two',
                'one',
            ],
            self::tags(
                HistoryGridRenderer::render(
                    $summaries,
                    ['per-page' => 'all', 'Debug' => ['mailCount' => '>0']],
                    '/debug',
                ),
            ),
            'A numeric comparison must narrow the captures.',
        );
        self::assertSame(
            [
                'none',
                'one',
                'two',
            ],
            self::tags(HistoryGridRenderer::render($summaries, ['per-page' => 'all', 'sort' => 'mailCount'], '/debug')),
            'Ascending order must lead with the lower count.',
        );
    }

    /**
     * @param array<string, mixed> $query Query naming no sortable attribute.
     */
    #[DataProviderExternal(HistoryGridRendererProvider::class, 'malformedSortQueries')]
    public function testMalformedSortKeepsNewestFirstOrder(array $query): void
    {
        self::assertSame(
            [
                'missing',
                'long',
                'short',
            ],
            self::tags(HistoryGridRenderer::render($this->summaries(), $query, '/debug')),
            'Invalid sort input must safely use newest-first order.',
        );
    }

    /**
     * @param string $attribute Metric the captures are ordered by.
     */
    #[DataProviderExternal(HistoryGridRendererProvider::class, 'numericSortAttributes')]
    public function testNumericAttributesKeepUnreportedMetricsLast(string $attribute): void
    {
        $summaries = $this->summaries();

        self::assertSame(
            [
                'short',
                'long',
                'missing',
            ],
            self::tags(HistoryGridRenderer::render($summaries, ['sort' => $attribute, 'per-page' => 'all'], '/debug')),
            'Ascending metrics must keep unavailable values last.',
        );
        self::assertSame(
            [
                'long',
                'short',
                'missing',
            ],
            self::tags(
                HistoryGridRenderer::render($summaries, ['sort' => "-{$attribute}", 'per-page' => 'all'], '/debug'),
            ),
            'Descending metrics must keep unavailable values last.',
        );
    }

    public function testQueryColumnAppearsOnlyWhenTheDatabasePanelIsRegistered(): void
    {
        $summaries = $this->databaseSummaries();

        $without = HistoryGridRenderer::render(
            $summaries,
            ['per-page' => 'all'],
            '/debug',
        );

        self::assertStringNotContainsString(
            '>Query</a>',
            $without,
            'A debugger without the Database panel must not offer the column.',
        );
        self::assertStringNotContainsString(
            'panel=db',
            $without,
            'A debugger without the Database panel must not link to it.',
        );

        $with = HistoryGridRenderer::render(
            $summaries,
            ['per-page' => 'all'],
            '/debug',
            $this->dbPanel(),
        );

        self::assertStringContainsString(
            '<th scope="col" class="yii-debug-col-num"><a href="/debug?per-page=all&amp;sort=sqlCount">Query</a></th>',
            $with,
            'The column must be sortable from its header.',
        );
        self::assertStringContainsString(
            '<a href="/debug/view?tag=calm&amp;panel=db" title="Executed 3 database queries.">3</a>',
            $with,
            'Each count must deep-link to the Database panel of its capture.',
        );
        self::assertStringContainsString(
            'name="Debug[sqlCount]" type="text" aria-label="Filter by Query count"',
            $with,
            'The column must expose a named filter.',
        );
    }

    public function testQueryColumnFlagsCriticalCountsAndExcessiveCallers(): void
    {
        $html = HistoryGridRenderer::render(
            $this->databaseSummaries(),
            ['per-page' => 'all'],
            '/debug',
            $this->dbPanel(),
        );

        self::assertStringContainsString(
            '<a href="/debug/view?tag=busy&amp;panel=db" title="Executed 12 database queries.">12 '
            . '<span title="Too many queries. Allowed count is 10',
            $html,
            'A count above the threshold must carry the warning.',
        );
        self::assertStringContainsString(
            '2 callers are making too many calls.">⚠</span></a>',
            $html,
            'Excessive callers must stack under the query warning.',
        );
        self::assertStringNotContainsString(
            'Executed 3 database queries.">3 <span',
            $html,
            'A count below the threshold must stay unflagged.',
        );
    }

    public function testQueryCountFiltersAndSortsTheCapturedRequests(): void
    {
        $summaries = $this->databaseSummaries();
        $dbPanel = $this->dbPanel();

        self::assertSame(
            ['busy'],
            self::tags(
                HistoryGridRenderer::render(
                    $summaries,
                    ['per-page' => 'all', 'Debug' => ['sqlCount' => '>5']],
                    '/debug',
                    $dbPanel,
                ),
            ),
            'A numeric comparison must narrow the captures.',
        );
        self::assertSame(
            [
                'calm',
                'busy',
            ],
            self::tags(
                HistoryGridRenderer::render(
                    $summaries,
                    ['per-page' => 'all', 'sort' => 'sqlCount'],
                    '/debug',
                    $dbPanel,
                ),
            ),
            'Ascending order must lead with the lower count.',
        );
        self::assertSame(
            [
                'busy',
                'calm',
            ],
            self::tags(
                HistoryGridRenderer::render(
                    $summaries,
                    ['per-page' => 'all', 'sort' => '-sqlCount'],
                    '/debug',
                    $dbPanel,
                ),
            ),
            'Descending order must lead with the higher count.',
        );
    }

    public function testSortRunsBeforePaginationAndPreservesFilterStateInLinks(): void
    {
        $page = HistoryGridRenderer::render(
            $this->summaries(),
            [
                'sort' => 'processingTime',
                'per-page' => '1',
                'page' => '2',
                'Debug' => ['method' => 'GET'],
            ],
            '/developer/debug',
        );

        self::assertSame(
            ['long'],
            self::tags($page),
            'Pagination must slice sorted rows, not sort a page independently.',
        );
        self::assertStringContainsString(
            'sort=-processingTime&amp;per-page=1&amp;Debug%5Bmethod%5D=GET',
            $page,
            'Sort toggles must retain filters and page size while resetting the page.',
        );
        self::assertStringContainsString(
            'aria-sort="ascending"',
            $page,
            'The active sort direction must be accessible.',
        );
    }

    /**
     * @param string $attribute Attribute the captures are ordered by.
     */
    #[DataProviderExternal(HistoryGridRendererProvider::class, 'textualSortAttributes')]
    public function testTextualAttributesOrderTheCapturedRequests(string $attribute): void
    {
        $summaries = $this->comparableSummaries();

        self::assertSame(
            [
                'alpha',
                'beta',
            ],
            self::tags(HistoryGridRenderer::render($summaries, ['sort' => $attribute], '/debug')),
            'Ascending order must lead with the lower value.',
        );
        self::assertSame(
            [
                'beta',
                'alpha',
            ],
            self::tags(HistoryGridRenderer::render($summaries, ['sort' => "-{$attribute}"], '/debug')),
            'Descending order must lead with the higher value.',
        );
        self::assertSame(
            ['beta'],
            self::criticalTags(HistoryGridRenderer::render($summaries, ['sort' => $attribute], '/debug')),
            'Only status `400` and above must flag the row.',
        );
    }

    public function testUnmatchedFiltersExplainTheEmptyResult(): void
    {
        $html = HistoryGridRenderer::render(
            $this->summaries(),
            ['Debug' => ['method' => 'POST']],
            '/debug',
        );

        self::assertSame(
            [],
            self::tags($html),
            'Unmatched filters must not display unrelated captures.',
        );
        self::assertStringContainsString(
            '<td colspan="12" class="yii-debug-muted">No requests match the current filters.</td>',
            $html,
            'An empty result must be explained in a muted cell.',
        );
    }

    /**
     * Returns two captures whose tag, IP, method, status code, AJAX flag, and URL all order `alpha` before `beta`.
     *
     * Their status codes `399` and `400` straddle the critical-row boundary.
     *
     * @return array<string, RequestSummary>
     */
    private function comparableSummaries(): array
    {
        return [
            'beta' => RequestSummary::create('beta')
                ->withRequest('/zulu', 'POST', '10.0.0.2', 1.0, true)
                ->withResponse(400),
            'alpha' => RequestSummary::create('alpha')
                ->withRequest('/alpha', 'GET', '10.0.0.1', 2.0)
                ->withResponse(399),
        ];
    }

    /**
     * @return list<string>
     */
    private static function criticalTags(string $html): array
    {
        preg_match_all('/<tr class="yii-debug-row-danger" data-yii-debug-tag="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    /**
     * Returns two captures whose query counts straddle the critical threshold, in the opposite order of their time.
     *
     * @return array<string, RequestSummary>
     */
    private function databaseSummaries(): array
    {
        return [
            'busy' => RequestSummary::create('busy')
                ->withRequest('/busy', 'GET', '', 1.0)
                ->withDatabase(12, 2),
            'calm' => RequestSummary::create('calm')
                ->withRequest('/calm', 'GET', '', 2.0)
                ->withDatabase(3),
        ];
    }

    private function dbPanel(): DbPanel
    {
        return (new DbPanel(new DbExplain(), new DebugUrlGenerator(), Trace::create()))->withThresholds(10, 5);
    }

    /**
     * Returns the markup on one line, so cells written across lines compare as one fragment.
     */
    private static function flat(string $html): string
    {
        return str_replace("\n", '', $html);
    }

    /**
     * @return array<string, RequestSummary>
     */
    private function summaries(): array
    {
        return [
            'missing' => RequestSummary::create('missing')
                ->withRequest('/missing', 'GET', '', 3.0),
            'long' => RequestSummary::create('long')
                ->withRequest('/long', 'GET', '', 2.0)
                ->withProfiling(0.2, 9_000_000),
            'short' => RequestSummary::create('short')
                ->withRequest('/short', 'GET', '', 1.0)
                ->withProfiling(0.1, 1_000_000),
        ];
    }

    /**
     * @return list<string>
     */
    private static function tags(string $html): array
    {
        preg_match_all('/data-yii-debug-tag="([^"]+)"/', $html, $matches);

        return $matches[1];
    }
}
