<?php

declare(strict_types=1);

namespace Yii3\Debug\Middleware;

use Closure;
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Instrumentation\InstrumentationGuard;
use PHPForge\Debug\Panel\Db\{DbSnapshot, DbSummary};
use PHPForge\Debug\Storage\{DebugSnapshot, RequestSummary, SnapshotStore};
use PHPForge\Debug\Toolbar\DebugHeader;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface, StreamFactoryInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use Throwable;
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Collector\{MailCollector, ProfilingCollector, RequestObserverInterface};
use Yii3\Debug\Web\{DebugUrlGenerator, ToolbarRenderer};
use Yiisoft\NetworkUtilities\{IpHelper, IpRanges};

use function count;
use function http_response_code;
use function is_float;
use function is_int;
use function is_string;
use function memory_get_peak_usage;
use function microtime;
use function number_format;
use function parse_url;
use function rawurlencode;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function uniqid;

use const PHP_URL_PATH;

/**
 * Captures debug snapshots and injects the toolbar into eligible HTML responses.
 *
 * Requests targeting the debugger pass through uncaptured, so {@see DebugRouteMiddleware} can serve them whichever of
 * the two runs first, and an application that answers the debugger paths itself can register this middleware alone.
 *
 * Debugger paths are recognized by {@see DebugUrlGenerator::matchPath()}, with or without the application base still
 * in front of them. Debugger URLs and the stored request URL use the application base and the URI prefix in effect when
 * the request reached the middleware, so a value changed further down the pipeline does not affect the capture of the
 * current request.
 */
final readonly class RequestCaptureMiddleware implements MiddlewareInterface
{
    /**
     * Generator recognizing the debugger paths and building the debugger URLs attached to the response.
     */
    private DebugUrlGenerator $urls;

    /**
     * Creates request-capture middleware with toolbar rendering, storage, policy, and optional collectors.
     *
     * @param ToolbarRenderer $renderer Renderer producing the toolbar markup injected into the response.
     * @param StreamFactoryInterface $streamFactory Factory building the rewritten response body.
     * @param SnapshotStore $store Store the capture is written to.
     * @param IpRanges $allowedIpRanges Ranges allowed to reach the debugger.
     * @param ToolbarOptions $options Settings carrying the route prefix, the history size, the excessive-caller
     * threshold, and the toolbar presentation.
     * @param CapturePolicy $capturePolicy Policy deciding which values are persisted and which are redacted.
     * @param CollectorCoordinator|null $collectorCoordinator Coordinator owning the collectors, or `null` to capture
     * nothing but the request summary.
     * @param DeferredCapture|null $deferredCapture Holder of the pending finalizer, or `null` to finalize inside the
     * pipeline. Deferral requires a coordinator; without one the capture is finalized immediately.
     * @param DebugUrlGenerator|null $urls Generator recognizing the debugger paths and building the debugger URLs
     * attached to the response, or `null` to use the route prefix of `$options` alone.
     */
    public function __construct(
        private ToolbarRenderer $renderer,
        private StreamFactoryInterface $streamFactory,
        private SnapshotStore $store,
        private IpRanges $allowedIpRanges,
        private ToolbarOptions $options,
        private CapturePolicy $capturePolicy,
        private CollectorCoordinator|null $collectorCoordinator,
        private DeferredCapture|null $deferredCapture,
        DebugUrlGenerator|null $urls = null,
    ) {
        $this->urls = $urls ?? new DebugUrlGenerator($options->routePrefix);
    }

    /**
     * Captures the request, then injects the toolbar into an eligible HTML response.
     *
     * A capture still pending from an earlier request is written before anything else, debugger pages and requests
     * from a disallowed address included: a worker that never dispatched the shutdown event stops the collectors
     * before serving them, so their activity stays out of that capture, and the capture reaches history at once. A
     * failing finalization propagates from the request that triggered it. {@see DebugRouteMiddleware} applies the
     * same rule, so the guarantee holds whichever of the two runs first.
     *
     * Requests targeting the debugger itself and requests from a disallowed address pass through untouched.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     * @param RequestHandlerInterface $handler Next handler in the middleware stack.
     *
     * @throws Throwable when the pending capture or the request handler fails.
     *
     * @return ResponseInterface Response, with the toolbar injected when the request qualifies.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->deferredCapture?->finalize();

        if ($this->urls->matchPath($request->getUri()->getPath()) !== null || $this->isAllowed($request) === false) {
            return $handler->handle($request);
        }

        $collectorCoordinator = $this->collectorCoordinator;

        if ($collectorCoordinator === null) {
            return $this->captureRequest($request, $handler);
        }

        $deferredCapture = $this->deferredCapture;

        if ($deferredCapture !== null) {
            return $this->deferCapture($request, $handler, $collectorCoordinator, $deferredCapture);
        }

        return $collectorCoordinator->run(
            fn(): ResponseInterface => $this->captureRequest($request, $handler),
        );
    }

    /**
     * Runs the request with the collectors active and writes the resulting capture before returning.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     * @param RequestHandlerInterface $handler Next handler in the middleware stack.
     *
     * @throws Throwable when the request handler fails.
     *
     * @return ResponseInterface Response produced by the handler.
     */
    private function captureRequest(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        $start = self::requestStart($request);

        [$response, $summary] = $this->handleRequest(
            $request,
            $handler,
            $start,
            self::tag(),
            $this->urls->uriPrefix(),
            $this->urls->routePrefix(),
        );

        $this->finalizeCapture($summary);

        return $response;
    }

    /**
     * Reads the remote address reported for the request.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     *
     * @return string Remote address of the request, or `''` when the server did not report one.
     */
    private static function clientIp(ServerRequestInterface $request): string
    {
        $clientIp = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($clientIp) && IpHelper::isIp($clientIp) ? $clientIp : '';
    }

    /**
     * Runs the request with the collectors active and hands the capture over to the application shutdown phase.
     *
     * Before the handler runs, the capture is armed with a fallback built from the request alone, so a script that
     * ends inside the handler, through `exit`, `dd()`, or a fatal error, still writes it with the status code PHP is
     * about to send. Once the handler returns, the complete capture replaces it.
     *
     * A handler failure drops the pending capture and stops the collectors, keeping the application failure primary.
     * The collectors also stop when the deferred finalization fails, and that failure reaches the shutdown phase.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     * @param RequestHandlerInterface $handler Next handler in the middleware stack.
     * @param CollectorCoordinator $collectorCoordinator Coordinator owning the collectors.
     * @param DeferredCapture $deferredCapture Holder of the pending finalizer.
     *
     * @throws Throwable when the collector startup or the request handler fails.
     *
     * @return ResponseInterface Response produced by the handler.
     */
    private function deferCapture(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        CollectorCoordinator $collectorCoordinator,
        DeferredCapture $deferredCapture,
    ): ResponseInterface {
        $collectorCoordinator->startup();

        $start = self::requestStart($request);

        $tag = self::tag();

        $uriPrefix = $this->urls->uriPrefix();

        $deferredCapture->arm(
            $this->finalizer(
                $collectorCoordinator,
                fn(): RequestSummary => $this->requestSummary($request, $tag, $start, $uriPrefix)
                    ->withResponse((int) http_response_code())
                    ->withProfiling(microtime(true) - $start, memory_get_peak_usage(true)),
            ),
        );

        try {
            [$response, $summary] = $this->handleRequest(
                $request,
                $handler,
                $start,
                $tag,
                $uriPrefix,
                $this->urls->routePrefix(),
            );
        } catch (Throwable $primaryFailure) {
            $deferredCapture->cancel();

            (new InstrumentationGuard())->observe($collectorCoordinator->shutdown(...));

            throw $primaryFailure;
        } finally {
            $deferredCapture->disarm();
        }

        $deferredCapture->defer(
            $this->finalizer(
                $collectorCoordinator,
                static fn(): RequestSummary => $summary->withProfiling(
                    microtime(true) - $start,
                    memory_get_peak_usage(true),
                ),
            ),
        );

        return $response;
    }

    /**
     * Captures every collector into the summary and writes the snapshot to the store.
     *
     * The summary records the `.eml` files the Mail collector stored, so the History grid counts them and a capture
     * rotated out of the history, or one that failed to commit, takes its files along, as the Yii2 log target does.
     *
     * @param RequestSummary $summary Metadata the capture is written for.
     *
     * @throws Throwable when the snapshot cannot be written.
     */
    private function finalizeCapture(RequestSummary $summary): void
    {
        $mailCollector = $this->collectorCoordinator?->collector('mail');

        if ($mailCollector instanceof MailCollector) {
            $mailFiles = $mailCollector->mailFiles();
            $summary = $summary->withMail(count($mailFiles), $mailFiles);
        }

        $snapshot = $this->collectorCoordinator?->capture($summary) ?? new DebugSnapshot($summary, [], []);

        if (isset($snapshot->panels['db'])) {
            $database = new DbSummary(DbSnapshot::fromArray($snapshot->panels['db'], '$.panels.db')->entries());
            $snapshot = new DebugSnapshot(
                $snapshot->summary->withDatabase(
                    $database->count,
                    $database->excessiveCallerCount($this->options->excessiveCallerThreshold),
                ),
                $snapshot->panels,
                $snapshot->failures,
            );
        }

        try {
            $result = $this->store->writeSnapshotResult($snapshot, $this->options->historySize);
        } catch (Throwable $failure) {
            if ($mailCollector instanceof MailCollector) {
                $mailCollector->removeFiles($snapshot->summary->mailFiles);
            }

            throw $failure;
        }

        if ($mailCollector instanceof MailCollector) {
            $referencedFiles = [];

            foreach ($result->removed as $removed) {
                $mailCollector->removeFiles($removed->mailFiles);
            }

            foreach ($result->entries as $entry) {
                foreach ($entry->mailFiles as $file) {
                    $referencedFiles[] = $file;
                }
            }

            $mailCollector->reconcileFiles($referencedFiles);
        }
    }

    /**
     * Builds the finalizer writing the capture for the summary it resolves, stopping the collectors even when the write
     * fails.
     *
     * @param CollectorCoordinator $collectorCoordinator Coordinator owning the collectors.
     * @param Closure(): RequestSummary $summary Resolves the summary when the finalizer runs, so its timing covers the
     * work done until then.
     *
     * @return Closure(): void Finalizer handed to {@see DeferredCapture}.
     */
    private function finalizer(CollectorCoordinator $collectorCoordinator, Closure $summary): Closure
    {
        return function () use ($collectorCoordinator, $summary): void {
            try {
                $this->finalizeCapture($summary());
            } finally {
                (new InstrumentationGuard())->observe($collectorCoordinator->shutdown(...));
            }
        };
    }

    /**
     * Runs the request phase, returning the final response and the summary its capture is finalized from.
     *
     * The toolbar is injected here, so a lazily rendered body is materialized before any collector is read.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     * @param RequestHandlerInterface $handler Next handler in the middleware stack.
     * @param float $start Request start, in seconds.
     * @param string $tag Tag the capture is stored under.
     * @param string $uriPrefix Application URI prefix read before the handler ran, restored in the stored URL.
     * @param string $routePrefix Base path of the debugger URLs, read before the handler ran.
     *
     * @throws Throwable when the request handler fails.
     *
     * @return array{ResponseInterface, RequestSummary} Response returned to the client, and its summary carrying the
     * handler timing.
     */
    private function handleRequest(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        float $start,
        string $tag,
        string $uriPrefix,
        string $routePrefix,
    ): array {
        $profilingCollector = $this->collectorCoordinator?->collector('profiling');
        $requestCollector = $this->collectorCoordinator?->collector('request');

        if ($profilingCollector instanceof ProfilingCollector) {
            $profilingCollector->collectRequestStart($start);
        }

        $observers = [];

        foreach ($this->collectorCoordinator?->collectors() ?? [] as $collector) {
            if ($collector instanceof RequestObserverInterface) {
                $observers[] = $collector;
                $collector->collectRequest($request);
            }
        }

        $response = $handler->handle($request);

        $processingTime = microtime(true) - $start;

        $response = $response
            ->withHeader(DebugHeader::TAG->value, $tag)
            ->withHeader(
                DebugHeader::DURATION->value,
                number_format($processingTime * 1000, thousands_separator: ''),
            )
            ->withHeader(
                DebugHeader::LINK->value,
                "{$routePrefix}/view?tag="
                    . rawurlencode($tag)
                    . '&panel=' . ($requestCollector === null ? 'config' : 'request'),
            );

        $injectToolbar = $this->shouldInject($request, $response);

        if ($injectToolbar) {
            $response = $response->withoutHeader('Content-Length');
        }

        foreach ($observers as $observer) {
            $observer->collectResponse($response);
        }

        $summary = $this->requestSummary($request, $tag, $start, $uriPrefix)
            ->withResponse($response->getStatusCode())
            ->withProfiling($processingTime, memory_get_peak_usage(true));

        if ($injectToolbar) {
            $toolbar = $this->renderer->render(
                dataUrl: "{$routePrefix}/toolbar?tag=" . rawurlencode($tag),
                skipUrls: $this->options->skipUrls,
                position: $this->options->position,
                height: $this->options->height,
            );
            $html = $this->renderer->inject((string) $response->getBody(), $toolbar);

            $response = $response->withBody($this->streamFactory->createStream($html));
        }

        return [$response, $summary];
    }

    /**
     * Returns whether the client address may reach the debugger.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     *
     * @return bool `true` when the client address falls in an allowed range; `false` otherwise.
     */
    private function isAllowed(ServerRequestInterface $request): bool
    {
        $clientIp = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($clientIp)
            && IpHelper::isIp($clientIp)
            && $this->allowedIpRanges->isAllowed($clientIp);
    }

    /**
     * Resolves one request-start origin shared by the summary and the profiler.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     *
     * @return float Request start, in seconds.
     */
    private static function requestStart(ServerRequestInterface $request): float
    {
        $start = $request->getServerParams()['REQUEST_TIME_FLOAT'] ?? null;

        return is_float($start) || is_int($start) ? $start : microtime(true);
    }

    /**
     * Starts the capture summary from the request alone, before any response exists.
     *
     * The application URI prefix is put back in front of a path that `Yiisoft\Yii\Middleware\Subfolder` stripped
     * before this middleware ran, so History shows the URL the client requested. A path outside the prefix always gets
     * it back. A path that equals the prefix or lies under it gets it back only when the path of the `REQUEST_URI`
     * server parameter equals the prefix followed by that path, which tells an application route starting with the base
     * apart from an unstripped path; otherwise it is kept as received, so a prefix left over from an earlier request is
     * never doubled.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     * @param string $tag Tag the capture is stored under.
     * @param float $start Request start, in seconds.
     * @param string $uriPrefix Application URI prefix read before the handler ran.
     *
     * @return RequestSummary Summary carrying the redacted URL, the method, the client address, and the start time.
     */
    private function requestSummary(
        ServerRequestInterface $request,
        string $tag,
        float $start,
        string $uriPrefix,
    ): RequestSummary {
        $uri = $request->getUri();
        $path = $uri->getPath();
        $prefixedPath = $uriPrefix . $path;

        if (
            ($path !== $uriPrefix && !str_starts_with($path, $uriPrefix . '/'))
            || self::requestTargetHasPath($request, $prefixedPath)
        ) {
            $uri = $uri->withPath($prefixedPath);
        }

        return RequestSummary::create($tag)
            ->withRequest(
                url: $this->capturePolicy->redactUrl((string) $uri),
                method: strtoupper($request->getMethod()),
                ip: self::clientIp($request),
                time: $start,
                ajax: strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest',
            );
    }

    /**
     * Returns whether the request target the server received has exactly the given path.
     *
     * The target is read from the `REQUEST_URI` server parameter, which `withUri()` does not change, and its path is
     * taken from the origin form (`/page?id=1`) or the absolute form (`https://example.test/page?id=1`). The target is
     * client-controlled, so it is only compared, never stored.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     * @param string $path Path the request target is compared with.
     *
     * @return bool `true` when `REQUEST_URI` is a string whose path equals `$path`; `false` when it differs, is missing,
     * is not a string, or has no readable path.
     */
    private static function requestTargetHasPath(ServerRequestInterface $request, string $path): bool
    {
        $target = $request->getServerParams()['REQUEST_URI'] ?? null;

        return is_string($target) && parse_url($target, PHP_URL_PATH) === $path;
    }

    /**
     * Returns whether the toolbar may be injected into the response body.
     *
     * @param ServerRequestInterface $request Request reaching the middleware.
     * @param ResponseInterface $response Response produced for the request.
     *
     * @return bool `true` when the toolbar may be injected into the body; `false` otherwise.
     */
    private function shouldInject(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        $statusCode = $response->getStatusCode();

        if (
            strtoupper($request->getMethod()) === 'HEAD'
            || $statusCode < 200
            || $statusCode === 204
            || $statusCode === 205
            || $statusCode === 304
        ) {
            return false;
        }

        if (strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest') {
            return false;
        }

        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        return str_contains($contentType, 'text/html') || str_contains($contentType, 'application/xhtml+xml');
    }

    /**
     * Generates the tag a new capture is stored under.
     *
     * @return string Unique, dot-free capture tag.
     */
    private static function tag(): string
    {
        return str_replace('.', '', uniqid('', true));
    }
}
