<?php

declare(strict_types=1);

namespace Yii3\Debug\Web;

use InvalidArgumentException;
use PHPForge\Debug\Routing\DebugUrlGeneratorInterface;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Router\UrlGeneratorInterface;

use function http_build_query;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;

use const PHP_QUERY_RFC3986;

/**
 * Builds Yii3 debugger URLs for context-aware panel renderers and recognizes the request paths the debugger serves.
 *
 * Every URL starts with the application base, followed by the debugger route prefix relative to it. The application
 * base is the URI prefix of the application URL generator, such as the one `Yiisoft\Yii\Middleware\Subfolder`
 * publishes for a subfolder deployment, or, when that prefix is empty, the root-relative `@baseUrl` alias. Both sources
 * are read on every call, because the application changes them per request on shared services.
 */
final readonly class DebugUrlGenerator implements DebugUrlGeneratorInterface
{
    /**
     * Debugger route prefix as configured, without a trailing slash.
     */
    private string $routePrefix;

    /**
     * Creates a URL generator for the normalized debugger route prefix.
     *
     * @param string $routePrefix Debugger route prefix, relative to the application base; a trailing slash is trimmed.
     * A prefix that already starts with the application base followed by `/` is used relative to that base, so the
     * base is not repeated.
     * @param UrlGeneratorInterface|null $urlGenerator Application URL generator supplying the URI prefix, or `null`
     * when there is none.
     * @param Aliases|null $aliases Application aliases supplying the `@baseUrl` fallback, or `null` when there are none.
     */
    public function __construct(
        string $routePrefix = '/debug',
        private UrlGeneratorInterface|null $urlGenerator = null,
        private Aliases|null $aliases = null,
    ) {
        $this->routePrefix = rtrim($routePrefix, '/');
    }

    /**
     * Builds the URL of the query plan for one stored statement.
     *
     * @param string $tag Capture holding the statement.
     * @param int $sequence Position of the statement within that capture.
     *
     * @return string URL of the plan page.
     */
    public function dbExplain(string $tag, int $sequence): string
    {
        return "{$this->routePrefix()}/db-explain?" . http_build_query(
            ['tag' => $tag, 'seq' => $sequence],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
    }

    /**
     * Returns the part of a request path below the debugger, when the path targets the debugger.
     *
     * The path matches when it equals, or lies under, either the debugger base returned by {@see routePrefix()},
     * as received without `Yiisoft\Yii\Middleware\Subfolder` or with it later in the pipeline, or the route prefix
     * relative to the application base, as received after `Subfolder` stripped the base. The debugger base is tried
     * first. A prefix must match whole path segments, so `/debugger` is not a debugger path under `/debug`.
     *
     * @param string $path Request path, without the query string.
     *
     * @return string|null Remainder after the prefix and its slash, such as `'view'` or `'toolbar'`, `''` for the
     * debugger root, or `null` when the path does not target the debugger.
     */
    public function matchPath(string $path): string|null
    {
        $applicationBase = $this->applicationBase();
        $relativePrefix = $this->relativeRoutePrefix($applicationBase);

        foreach ([$applicationBase . $relativePrefix, $relativePrefix] as $prefix) {
            if ($path === $prefix) {
                return '';
            }

            if (str_starts_with($path, $prefix . '/')) {
                return substr($path, strlen($prefix) + 1);
            }
        }

        return null;
    }

    /**
     * Builds a panel URL while keeping the captured tag and target panel authoritative.
     *
     * @param string $tag Capture to open.
     * @param string $panel Panel to open within that capture.
     * @param array<array-key, mixed> $queryParams Extra query parameters; route-owned keys are ignored.
     *
     * @return string URL of the panel view.
     */
    public function panel(string $tag, string $panel, array $queryParams = []): string
    {
        unset($queryParams['tag'], $queryParams['panel']);

        $query = http_build_query(
            ['tag' => $tag, 'panel' => $panel] + $queryParams,
            '',
            '&',
            PHP_QUERY_RFC3986,
        );

        return "{$this->routePrefix()}/view?{$query}";
    }

    /**
     * Returns the debugger base every debugger URL is built on.
     *
     * @return string Application base followed by the route prefix relative to it, without a trailing slash.
     */
    public function routePrefix(): string
    {
        $applicationBase = $this->applicationBase();

        return $applicationBase . $this->relativeRoutePrefix($applicationBase);
    }

    /**
     * Returns the URI prefix the application URL generator currently reports.
     *
     * @return string URI prefix without a trailing slash, or `''` when there is no URL generator or the application
     * runs at the host root.
     */
    public function uriPrefix(): string
    {
        return rtrim($this->urlGenerator?->getUriPrefix() ?? '', '/');
    }

    /**
     * Returns the path the application is served under.
     *
     * @return string URI prefix of the URL generator when it is not empty; otherwise the `@baseUrl` alias when it is
     * a root-relative path; otherwise `''`.
     */
    private function applicationBase(): string
    {
        $uriPrefix = $this->uriPrefix();

        return $uriPrefix === '' ? $this->baseUrlAlias() : $uriPrefix;
    }

    /**
     * Returns the `@baseUrl` alias when it names a root-relative path.
     *
     * The alias service trims trailing slashes when an alias is set, so the alias `/` yields `''`.
     *
     * @return string Alias value, or `''` when there is no alias service, the alias is undefined, or its value is an
     * absolute or protocol-relative URL.
     */
    private function baseUrlAlias(): string
    {
        try {
            $baseUrl = $this->aliases?->get('@baseUrl') ?? '';
        } catch (InvalidArgumentException) {
            return '';
        }

        return str_starts_with($baseUrl, '/') && !str_starts_with($baseUrl, '//') ? $baseUrl : '';
    }

    /**
     * Returns the configured route prefix relative to the application base.
     *
     * @param string $applicationBase Path the application is served under, as {@see applicationBase()} returns it.
     *
     * @return string Route prefix without the leading application base when it starts with that base followed by `/`;
     * otherwise the configured route prefix.
     */
    private function relativeRoutePrefix(string $applicationBase): string
    {
        return str_starts_with($this->routePrefix, $applicationBase . '/')
            ? substr($this->routePrefix, strlen($applicationBase))
            : $this->routePrefix;
    }
}
