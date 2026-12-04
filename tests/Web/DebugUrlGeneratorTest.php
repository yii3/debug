<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Web;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use Yii3\Debug\Tests\Provider\DebugUrlGeneratorProvider;
use Yii3\Debug\Tests\Support\Stubs\UrlGeneratorStub;
use Yii3\Debug\Web\DebugUrlGenerator;
use Yiisoft\Aliases\Aliases;

/**
 * Unit tests for {@see DebugUrlGenerator} building debugger URLs on the application base and recognizing debugger paths.
 *
 * {@see DebugUrlGeneratorProvider} for test case data providers.
 */
#[Group('routing')]
final class DebugUrlGeneratorTest extends TestCase
{
    public function testBuildsPanelUrlAndReplacesReservedParameters(): void
    {
        $urls = new DebugUrlGenerator();

        self::assertSame(
            '/debug/view?tag=request%201&panel=app.example&page=2',
            $urls->panel(
                'request 1',
                'app.example',
                ['tag' => 'stale', 'panel' => 'stale', 'page' => 2],
            ),
            'Panel URLs must preserve the requested target instead of stale query values.',
        );
    }

    /**
     * @param string|null $uriPrefix Prefix the application URL generator reports, or `null` for no URL generator.
     * @param array<string, string>|null $aliases Application aliases, or `null` for no alias service.
     * @param string $routePrefix Configured debugger route prefix.
     * @param string $expectedUriPrefix Expected URI prefix of the URL generator alone.
     * @param string $expectedBase Expected debugger base.
     */
    #[DataProviderExternal(DebugUrlGeneratorProvider::class, 'applicationBases')]
    public function testBuildsUrlsOnTheApplicationBase(
        string|null $uriPrefix,
        array|null $aliases,
        string $routePrefix,
        string $expectedUriPrefix,
        string $expectedBase,
    ): void {
        $urls = new DebugUrlGenerator(
            $routePrefix,
            $uriPrefix === null ? null : new UrlGeneratorStub($uriPrefix),
            $aliases === null ? null : new Aliases($aliases),
        );

        self::assertSame(
            $expectedUriPrefix,
            $urls->uriPrefix(),
            'URI prefix must come from the URL generator alone.',
        );
        self::assertSame(
            $expectedBase,
            $urls->routePrefix(),
            'Debugger base must join the application base and the relative route prefix.',
        );
        self::assertSame(
            "{$expectedBase}/view?tag=request-1&panel=db",
            $urls->panel('request-1', 'db'),
            'Panel URL must start with the debugger base.',
        );
        self::assertSame(
            "{$expectedBase}/db-explain?tag=request-1&seq=3",
            $urls->dbExplain('request-1', 3),
            'Query-plan URL must start with the debugger base.',
        );
    }

    /**
     * @param string|null $uriPrefix Prefix the application URL generator reports, or `null` for no URL generator.
     * @param string $routePrefix Configured debugger route prefix.
     * @param string $expectedUriPrefix Expected normalized URI prefix.
     * @param string $expectedBase Expected base path of every debugger URL.
     * @param string $expectedPanel Expected panel URL.
     * @param string $expectedExplain Expected query-plan URL.
     */
    #[DataProviderExternal(DebugUrlGeneratorProvider::class, 'uriPrefixes')]
    public function testBuildsUrlsOnTheApplicationUriPrefix(
        string|null $uriPrefix,
        string $routePrefix,
        string $expectedUriPrefix,
        string $expectedBase,
        string $expectedPanel,
        string $expectedExplain,
    ): void {
        $urls = new DebugUrlGenerator(
            $routePrefix,
            $uriPrefix === null ? null : new UrlGeneratorStub($uriPrefix),
        );

        self::assertSame(
            $expectedUriPrefix,
            $urls->uriPrefix(),
            'URI prefix must be reported without a trailing slash.',
        );
        self::assertSame(
            $expectedBase,
            $urls->routePrefix(),
            'Base path must join the URI prefix and the route prefix.',
        );
        self::assertSame(
            $expectedPanel,
            $urls->panel('request-1', 'db'),
            'Panel URL must start with the base path.',
        );
        self::assertSame(
            $expectedExplain,
            $urls->dbExplain('request-1', 3),
            'Query-plan URL must start with the base path.',
        );
    }

    /**
     * @param string|null $uriPrefix Prefix the application URL generator reports, or `null` for no URL generator.
     * @param array<string, string>|null $aliases Application aliases, or `null` for no alias service.
     * @param string $routePrefix Configured debugger route prefix.
     * @param string $path Received request path.
     * @param string|null $expected Expected remainder below the debugger, or `null` for an application path.
     */
    #[DataProviderExternal(DebugUrlGeneratorProvider::class, 'debuggerPaths')]
    public function testMatchesDebuggerPathsWithAndWithoutTheApplicationBase(
        string|null $uriPrefix,
        array|null $aliases,
        string $routePrefix,
        string $path,
        string|null $expected,
    ): void {
        $urls = new DebugUrlGenerator(
            $routePrefix,
            $uriPrefix === null ? null : new UrlGeneratorStub($uriPrefix),
            $aliases === null ? null : new Aliases($aliases),
        );

        self::assertSame(
            $expected,
            $urls->matchPath($path),
            'Remainder below the debugger must match the received path.',
        );
    }

    public function testNormalizesTrailingSlashesInTheRoutePrefix(): void
    {
        $urls = new DebugUrlGenerator('/tools/debug/');

        self::assertSame(
            '/tools/debug',
            $urls->routePrefix(),
            'Trailing slashes must be removed from the prefix.',
        );
        self::assertSame(
            '/tools/debug/view?tag=request-1&panel=log&Debug%5BstatusCode%5D=500',
            $urls->panel('request-1', 'log', ['Debug' => ['statusCode' => 500]]),
            'Nested filters must use RFC 3986 query encoding.',
        );
    }

    public function testReadsTheBaseUrlAliasSetAfterConstruction(): void
    {
        $aliases = new Aliases(['@baseUrl' => '/']);

        $urls = new DebugUrlGenerator('/debug', null, $aliases);

        self::assertSame(
            '/debug',
            $urls->routePrefix(),
            'Debugger base must start at the host root before the alias changes.',
        );

        $aliases->set('@baseUrl', '/api');

        self::assertSame(
            '/api/debug/view?tag=request-1&panel=log',
            $urls->panel('request-1', 'log'),
            'Panel URL must follow the alias set later.',
        );
        self::assertSame(
            'toolbar',
            $urls->matchPath('/api/debug/toolbar'),
            'Matching must follow the alias set later.',
        );
    }

    public function testReadsTheUriPrefixSetAfterConstruction(): void
    {
        $urlGenerator = new UrlGeneratorStub();

        $urls = new DebugUrlGenerator('/debug', $urlGenerator);

        self::assertSame(
            '/debug',
            $urls->routePrefix(),
            'Base path must start at the host root before a prefix is set.',
        );

        $urlGenerator->setUriPrefix('/api');

        self::assertSame(
            '/api',
            $urls->uriPrefix(),
            'URI prefix must reflect the current application value.',
        );
        self::assertSame(
            '/api/debug/view?tag=request-1&panel=log',
            $urls->panel('request-1', 'log'),
            'Panel URL must follow the prefix set by a later request.',
        );
    }
}
