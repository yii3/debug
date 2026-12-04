<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Middleware\RequestCaptureMiddlewareTest} test cases.
 */
final class RequestCaptureMiddlewareProvider
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function debuggerPathsUnderAnApplicationBase(): iterable
    {
        yield 'unstripped path' => ['/api/debug/toolbar'];
        yield 'path stripped by Subfolder' => ['/debug/toolbar'];
    }
    /**
     * @return iterable<string, array{string}>
     */
    public static function injectedContentTypes(): iterable
    {
        yield 'upper-case HTML' => ['TEXT/HTML; charset=UTF-8'];
        yield 'XHTML' => ['application/xhtml+xml'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function passThroughRequests(): iterable
    {
        yield 'debugger path' => [
            '/debug/toolbar',
            '127.0.0.1',
        ];
        yield 'denied client' => [
            '/',
            '203.0.113.10',
        ];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function storedUrls(): iterable
    {
        yield 'path stripped by Subfolder' => [
            '/api',
            'https://example.test/page?id=1',
            'https://example.test/api/page?id=1',
        ];
        yield 'stripped site root' => [
            '/api',
            'https://example.test/',
            'https://example.test/api/',
        ];
        yield 'stripped path sharing the first characters of the prefix' => [
            '/api',
            'https://example.test/apiary',
            'https://example.test/api/apiary',
        ];
        yield 'path already under the prefix' => [
            '/api',
            'https://example.test/api/page',
            'https://example.test/api/page',
        ];
        yield 'path equal to the prefix' => [
            '/api',
            'https://example.test/api',
            'https://example.test/api',
        ];
        yield 'application at the host root' => [
            '',
            'https://example.test/page',
            'https://example.test/page',
        ];
    }

    /**
     * @return iterable<string, array{string, int, array<string, string>}>
     */
    public static function uninjectedResponses(): iterable
    {
        yield 'HEAD request' => [
            'HEAD',
            200,
            [],
        ];
        yield 'lower-case HEAD request' => [
            'head',
            200,
            [],
        ];
        yield 'informational status' => ['GET', 103, []];
        yield 'no content' => [
            'GET',
            204,
            [],
        ];
        yield 'reset content' => [
            'GET',
            205,
            [],
        ];
        yield 'not modified' => [
            'GET',
            304,
            [],
        ];
        yield 'AJAX request' => [
            'GET',
            200,
            ['X-Requested-With' => 'XMLHttpRequest'],
        ];
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function uriPrefixCaptureModes(): iterable
    {
        yield 'summary only' => [
            false,
            false,
        ];
        yield 'collectors finalized in the pipeline' => [
            true,
            false,
        ];
        yield 'collectors finalized at shutdown' => [
            true,
            true,
        ];
    }
}
