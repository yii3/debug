<?php

declare(strict_types=1);

namespace Yii3\Debug\Collector;

use LogicException;
use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\CollectorInterface;
use PHPForge\Debug\Helper\SensitiveDataRedactor;
use PHPForge\Debug\Panel\Request\{RequestMessage, RequestSnapshot};
use PHPForge\Debug\Panel\Request\Routing\RouteDefinition;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface, UploadedFileInterface};
use Yii3\Debug\Exception\Message;
use Yii3\Debug\Routing\RouteDefinitionExtractor;
use Yiisoft\Router\{CurrentRoute, RouteCollectionInterface};

use function count;
use function http_response_code;
use function is_array;
use function is_string;
use function min;
use function preg_replace_callback;
use function reset;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strlen;
use function strtolower;
use function substr;

/**
 * Captures PSR-7 request and response state in the canonical Request panel shape.
 */
final class RequestCollector implements CollectorInterface, RequestObserverInterface
{
    /**
     * Header fields whose complete value is a URI reference rather than a compound field value.
     *
     * @var array<string, true>
     */
    private const array URL_HEADERS = [
        'content-location' => true,
        'destination' => true,
        'location' => true,
        'origin' => true,
        'referer' => true,
        'referrer' => true,
    ];

    /**
     * @var array<string, mixed>|null
     */
    private array|null $request = null;
    /**
     * @var array<string, mixed>|null
     */
    private array|null $response = null;
    /**
     * Whether the collector is capturing for the current request.
     */
    private bool $started = false;

    /**
     * Creates a request collector with routing context and the capture policy.
     *
     * @param CurrentRoute|null $currentRoute Route matched for the request, or `null` when routing did not run.
     * @param RouteCollectionInterface|null $routes Live route collection, or `null` when it cannot be resolved.
     * @param CapturePolicy $capturePolicy Policy deciding which values are persisted and which are redacted.
     */
    public function __construct(
        private readonly CurrentRoute|null $currentRoute = null,
        private readonly RouteCollectionInterface|null $routes = null,
        private readonly CapturePolicy $capturePolicy = new CapturePolicy(),
    ) {}

    /**
     * Encodes the captured request and response into the Request panel payload.
     *
     * When the handler never returned a response, because the script ended inside it through `exit`, `dd()`, or a
     * fatal error, the response half carries the matched route and the status code PHP is about to send, without
     * headers, since no PSR-7 response exists.
     *
     * @return array<string, mixed>|null Encoded Request panel payload; `null` when the request was not observed.
     */
    public function capture(): array|null
    {
        if ($this->started === false || $this->request === null) {
            return null;
        }

        return RequestSnapshot::capture(
            [...$this->request, ...($this->response ?? $this->responseData([], (int) http_response_code()))],
        )->jsonSerialize();
    }

    /**
     * Records the request line, headers, body, and matched route, applying the capture policy.
     *
     * @param ServerRequestInterface $request Request reaching the debugger middleware.
     */
    public function collectRequest(ServerRequestInterface $request): void
    {
        if ($this->started === false) {
            throw new LogicException(
                Message::REQUEST_COLLECTOR_NOT_STARTED->getMessage(),
            );
        }

        $parsedBody = $request->getParsedBody();
        $rawBody = $this->rawBody($request);
        $requestBody = $rawBody === '' ? [] : $this->capturePolicy->redactBody($rawBody, $parsedBody);
        $userAgent = $request->getHeaderLine('User-Agent');

        $isAjax = strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest';

        $this->request = $this->capturePolicy->redact([
            'action' => null,
            'actionParams' => [],
            'flashes' => [],
            'general' => [
                'isAjax' => $isAjax,
                'isFlash' => stripos($userAgent, 'Shockwave') !== false || stripos($userAgent, 'Flash') !== false,
                'isPjax' => $isAjax && $request->hasHeader('X-Pjax'),
                'isSecureConnection' => $request->getUri()->getScheme() === 'https',
                'method' => $request->getMethod(),
            ],
            'requestBody' => $requestBody === [] ? [] : [
                RequestMessage::CONTENT_TYPE->value => $request->getHeaderLine('Content-Type'),
                RequestMessage::DECODED->value => $requestBody['decoded'],
                'Raw' => $requestBody['raw'],
            ],
            'requestHeaders' => $this->collapseHeaders($request->getHeaders()),
            'route' => '',
            'COOKIE' => $request->getCookieParams(),
            'FILES' => self::uploadedFiles($request->getUploadedFiles()),
            'GET' => $request->getQueryParams(),
            'POST' => is_array($parsedBody) ? $parsedBody : [],
            'SERVER' => $this->redactServerParams($request->getServerParams()),
            'SESSION' => [],
        ]);
    }

    /**
     * Records the response status and headers, applying the capture policy.
     *
     * @param ResponseInterface $response Response produced for the captured request.
     */
    public function collectResponse(ResponseInterface $response): void
    {
        if ($this->started === false) {
            throw new LogicException(
                Message::RESPONSE_COLLECTOR_NOT_STARTED->getMessage(),
            );
        }

        $this->response = $this->responseData($response->getHeaders(), $response->getStatusCode());
    }

    /**
     * Returns the stable identifier of this collector.
     *
     * @return string Stable ID pairing this collector with its panel.
     */
    public function id(): string
    {
        return 'request';
    }

    /**
     * Stops capturing and clears the data accumulated for the request.
     */
    public function shutdown(): void
    {
        $this->started = false;
        $this->request = null;
        $this->response = null;
    }

    /**
     * Starts capturing, discarding anything left from a previous request.
     */
    public function startup(): void
    {
        if ($this->started) {
            return;
        }

        $this->request = null;
        $this->response = null;
        $this->started = true;
    }

    /**
     * Redacts every header value and collapses single-value headers to a plain string.
     *
     * @param array<array-key, array<array-key, string>> $headers Header values keyed by header name.
     *
     * @return array<array-key, array<array-key, string>|string> Redacted headers, single values unwrapped.
     */
    private function collapseHeaders(array $headers): array
    {
        $collapsed = [];

        foreach ($headers as $name => $values) {
            foreach ($values as $index => $value) {
                $values[$index] = $this->redactHeaderValue((string) $name, $value);
            }

            $collapsed[$name] = count($values) === 1 ? reset($values) : $values;
        }

        return $collapsed;
    }

    /**
     * Reads a seekable request body without changing its cursor and never consumes a non-seekable stream.
     *
     * @param ServerRequestInterface $request Request whose body is read.
     *
     * @return string Body contents, or `''` when the stream cannot be read without consuming it.
     */
    private function rawBody(ServerRequestInterface $request): string
    {
        $body = $request->getBody();

        if ($body->isSeekable() === false) {
            return '';
        }

        $position = $body->tell();

        try {
            $body->seek(0);

            $remaining = $this->capturePolicy->maxBodyBytes();
            $raw = '';

            while ($remaining > 0 && $body->eof() === false) {
                $chunk = $body->read(min(8192, $remaining));

                if ($chunk === '') {
                    break;
                }

                $raw .= $chunk;
                $remaining -= strlen($chunk);
            }

            if ($remaining === 0 && $body->eof() === false) {
                $raw .= $body->read(1);
            }
        } finally {
            $body->seek($position);
        }

        return $raw;
    }

    /**
     * Redacts one header value, rewriting the URLs inside a `Link` header instead of masking it whole.
     *
     * @param string $name Header name deciding whether the value is sensitive.
     * @param string $value Raw header value.
     *
     * @return string Value as captured, redacted when the policy marks the header sensitive.
     */
    private function redactHeaderValue(string $name, string $value): string
    {
        $name = strtolower($name);

        if ($name === 'link') {
            return preg_replace_callback(
                '~<([^>]*)>~',
                fn(array $matches): string => '<' . $this->capturePolicy->redactUrl($matches[1]) . '>',
                $value,
            ) ?? $value;
        }

        if (
            isset(self::URL_HEADERS[$name])
            || str_ends_with($name, '-location')
            || str_ends_with($name, '-uri')
            || str_ends_with($name, '-url')
        ) {
            return $this->capturePolicy->redactUrl($value);
        }

        return $this->capturePolicy->redactText($value);
    }

    /**
     * Redacts route fields while retaining the persisted definition's scalar schema.
     *
     * @param RouteDefinition|null $definition Route matched for the request, or `null` when none was.
     *
     * @return array{
     *     name: string,
     *     pattern: string,
     *     methods: list<string>,
     *     hosts: list<string>,
     *     action: string|null,
     *     middlewares: list<string>|null,
     *     target?: string,
     *     suffix?: string,
     *     mode?: string,
     *     type?: string
     * }|null Redacted definition, or `null` when no route was matched.
     */
    private function redactRouteDefinition(RouteDefinition|null $definition): array|null
    {
        if (
            $definition === null
            || $this->capturePolicy->isSensitiveKey('route')
            || $this->capturePolicy->isSensitiveKey('routeDefinition')
        ) {
            return null;
        }

        $data = $this->capturePolicy->redact($definition->toArray());

        foreach (['methods' => 'method', 'hosts' => 'host', 'middlewares' => 'middleware'] as $key => $alias) {
            if ($this->capturePolicy->isSensitiveKey($alias)) {
                $data[$key] = [SensitiveDataRedactor::PLACEHOLDER];
            } elseif (is_string($data[$key] ?? null)) {
                $data[$key] = [$data[$key]];
            }
        }

        return RouteDefinition::fromArray($data)->toArray();
    }

    /**
     * Redacts the server entries that repeat request data before the capture policy applies to the whole tree.
     *
     * `QUERY_STRING` and `REQUEST_URI` are redacted as URLs. A string `HTTP_*` entry is the server copy of a request
     * header, so it gets the treatment of that header: it is replaced when the policy lists the header name, rewritten
     * as a URL when the header carries one, and redacted as text otherwise.
     *
     * @param array<array-key, mixed> $server Captured server entries.
     *
     * @return array<array-key, mixed> Server entries with their request data redacted.
     */
    private function redactServerParams(array $server): array
    {
        foreach ($server as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                continue;
            }

            $normalizedName = strtolower($name);

            if ($normalizedName === 'query_string') {
                $server[$name] = substr($this->capturePolicy->redactUrl('?' . $value), 1);

                continue;
            }

            if ($normalizedName === 'request_uri') {
                $server[$name] = $this->capturePolicy->redactUrl($value);
            } elseif (str_starts_with($normalizedName, 'http_')) {
                $header = str_replace('_', '-', substr($normalizedName, 5));

                $server[$name] = $this->capturePolicy->isSensitiveKey($header)
                    ? SensitiveDataRedactor::PLACEHOLDER
                    : $this->redactHeaderValue($header, $value);
            }
        }

        return $server;
    }

    /**
     * Builds the response half of the payload: the matched route, the redacted headers, and the status code.
     *
     * @param array<array-key, array<array-key, string>> $headers Response header values keyed by header name.
     * @param int $statusCode Response status code.
     *
     * @return array<string, mixed> Redacted response half of the Request panel payload.
     */
    private function responseData(array $headers, int $statusCode): array
    {
        $route = $this->currentRoute?->getName() ?? '';

        $routeDefinition = $route === '' ? null : RouteDefinitionExtractor::find($route, $this->routes);

        $routeDefinition ??= $this->currentRoute === null
            ? null
            : RouteDefinitionExtractor::fromCurrentRoute($this->currentRoute);

        $response = $this->capturePolicy->redact(
            [
                'action' => $routeDefinition?->getAction(),
                'actionParams' => $this->currentRoute?->getArguments() ?? [],
                'responseHeaders' => $this->collapseHeaders($headers),
                'route' => $route,
                'routeDefinition' => null,
                'statusCode' => $statusCode,
            ],
        );

        $response['routeDefinition'] = $this->redactRouteDefinition($routeDefinition);

        return $response;
    }

    /**
     * Summarizes the uploaded files by name, media type, size, and error, without retaining their contents.
     *
     * @param array<array-key, mixed> $uploadedFiles Uploaded files, nested as the request exposes them.
     *
     * @return array<array-key, mixed> Metadata mirroring the uploaded-file tree.
     */
    private static function uploadedFiles(array $uploadedFiles): array
    {
        $summary = [];

        foreach ($uploadedFiles as $name => $file) {
            if ($file instanceof UploadedFileInterface) {
                $summary[$name] = [
                    'name' => $file->getClientFilename(),
                    'type' => $file->getClientMediaType(),
                    'size' => $file->getSize(),
                    'error' => $file->getError(),
                ];

                continue;
            }

            if (is_array($file)) {
                $summary[$name] = self::uploadedFiles($file);
            }
        }

        return $summary;
    }
}
