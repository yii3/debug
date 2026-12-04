<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Web\DebugRequestHandlerTest} test cases.
 */
final class DebugRequestHandlerProvider
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function applicationBasePaths(): iterable
    {
        yield 'unstripped history' => ['/api/debug', 'history'];
        yield 'unstripped history with trailing slash' => ['/api/debug/', 'history'];
        yield 'unstripped configuration' => ['/api/debug/view', 'config'];
        yield 'stripped history' => ['/debug', 'history'];
        yield 'stripped toolbar data' => ['/debug/toolbar', 'toolbar'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paths(): iterable
    {
        yield 'comparison' => ['/debug/compare', 'compare'];
        yield 'configuration' => ['/debug/view', 'config'];
        yield 'database explain' => ['/debug/db-explain', 'db-explain'];
        yield 'history with query' => ['/debug?page=2', 'history'];
        yield 'history with trailing slash' => ['/debug/', 'history'];
        yield 'history' => ['/debug', 'history'];
        yield 'mail download' => ['/debug/download-mail', 'download-mail'];
        yield 'php info' => ['/debug/php-info', 'php-info'];
        yield 'toolbar data' => ['/debug/toolbar', 'toolbar'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownApplicationBasePaths(): iterable
    {
        yield 'unstripped unknown endpoint' => ['/api/debug/nope'];
        yield 'unstripped sibling path' => ['/api/debugger'];
        yield 'application base' => ['/api'];
    }
}
