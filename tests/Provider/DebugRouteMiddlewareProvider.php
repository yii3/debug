<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Middleware\DebugRouteMiddlewareTest} test cases.
 */
final class DebugRouteMiddlewareProvider
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function applicationPathsUnderAnApplicationBase(): iterable
    {
        yield 'application base' => ['/api'];
        yield 'unstripped sibling path' => ['/api/debugger'];
        yield 'stripped sibling path' => ['/debugger'];
        yield 'prefix deeper in the path' => ['/api/site/debug'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function debuggerPathsUnderAnApplicationBase(): iterable
    {
        yield 'unstripped path' => ['/api/debug/toolbar'];
        yield 'path stripped by Subfolder' => ['/debug/toolbar'];
    }
}
