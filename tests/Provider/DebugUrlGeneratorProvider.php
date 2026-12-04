<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Web\DebugUrlGeneratorTest} test cases.
 */
final class DebugUrlGeneratorProvider
{
    /**
     * @return iterable<string, array{string|null, array<string, string>|null, string, string, string}>
     */
    public static function applicationBases(): iterable
    {
        yield 'URL generator prefix wins over the alias' => [
            '/api',
            ['@baseUrl' => '/web'],
            '/debug',
            '/api',
            '/api/debug',
        ];
        yield 'empty URL generator prefix falls back to the alias' => [
            '',
            ['@baseUrl' => '/api'],
            '/debug',
            '',
            '/api/debug',
        ];
        yield 'alias at the host root' => [
            null,
            ['@baseUrl' => '/'],
            '/debug',
            '',
            '/debug',
        ];
        yield 'alias subfolder' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '',
            '/api/debug',
        ];
        yield 'alias subfolder with a trailing slash' => [
            null,
            ['@baseUrl' => '/api/'],
            '/debug',
            '',
            '/api/debug',
        ];
        yield 'alias resolved through another alias' => [
            null,
            ['@web' => '/site', '@baseUrl' => '@web/app'],
            '/debug',
            '',
            '/site/app/debug',
        ];
        yield 'undefined alias' => [
            null,
            ['@assetsUrl' => '/assets'],
            '/debug',
            '',
            '/debug',
        ];
        yield 'absolute alias URL' => [
            null,
            ['@baseUrl' => 'https://example.test/api'],
            '/debug',
            '',
            '/debug',
        ];
        yield 'protocol-relative alias URL' => [
            null,
            ['@baseUrl' => '//cdn.example.test/api'],
            '/debug',
            '',
            '/debug',
        ];
        yield 'no aliases' => [
            null,
            null,
            '/debug',
            '',
            '/debug',
        ];
        yield 'route prefix including the alias base' => [
            null,
            ['@baseUrl' => '/api'],
            '/api/debug',
            '',
            '/api/debug',
        ];
        yield 'route prefix including the URL generator prefix' => [
            '/api',
            null,
            '/api/debug/',
            '/api',
            '/api/debug',
        ];
        yield 'route prefix equal to the base' => [
            null,
            ['@baseUrl' => '/api'],
            '/api',
            '',
            '/api/api',
        ];
        yield 'route prefix sharing only the first characters of the base' => [
            null,
            ['@baseUrl' => '/api'],
            '/apiary/debug',
            '',
            '/api/apiary/debug',
        ];
        yield 'route prefix including a subfolder before the base is known' => [
            null,
            ['@baseUrl' => '/'],
            '/api/debug',
            '',
            '/api/debug',
        ];
    }

    /**
     * @return iterable<string, array{string|null, array<string, string>|null, string, string, string|null}>
     */
    public static function debuggerPaths(): iterable
    {
        yield 'root application, debugger root' => [
            null,
            null,
            '/debug',
            '/debug',
            '',
        ];
        yield 'root application, debugger root with a trailing slash' => [
            null,
            null,
            '/debug',
            '/debug/',
            '',
        ];
        yield 'root application, endpoint' => [
            null,
            null,
            '/debug',
            '/debug/view',
            'view',
        ];
        yield 'root application, nested remainder' => [
            null,
            null,
            '/debug',
            '/debug/view/extra',
            'view/extra',
        ];
        yield 'root application, sibling path' => [
            null,
            null,
            '/debug',
            '/debugger',
            null,
        ];
        yield 'root application, site root' => [
            null,
            null,
            '/debug',
            '/',
            null,
        ];
        yield 'root application, prefix deeper in the path' => [
            null,
            null,
            '/debug',
            '/site/debug',
            null,
        ];
        yield 'alias base, unstripped debugger root' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '/api/debug',
            '',
        ];
        yield 'alias base, unstripped endpoint' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '/api/debug/toolbar',
            'toolbar',
        ];
        yield 'alias base, stripped debugger root' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '/debug',
            '',
        ];
        yield 'alias base, stripped endpoint' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '/debug/view',
            'view',
        ];
        yield 'alias base, unstripped sibling path' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '/api/debugger',
            null,
        ];
        yield 'alias base, stripped sibling path' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '/debugger',
            null,
        ];
        yield 'alias base, application base alone' => [
            null,
            ['@baseUrl' => '/api'],
            '/debug',
            '/api',
            null,
        ];
        yield 'URL generator base, stripped endpoint' => [
            '/api',
            null,
            '/debug',
            '/debug/php-info',
            'php-info',
        ];
        yield 'URL generator base, unstripped endpoint' => [
            '/api',
            null,
            '/debug',
            '/api/debug/compare',
            'compare',
        ];
        yield 'route prefix including the base, unstripped' => [
            null,
            ['@baseUrl' => '/api'],
            '/api/debug',
            '/api/debug/view',
            'view',
        ];
        yield 'route prefix including the base, stripped' => [
            null,
            ['@baseUrl' => '/api'],
            '/api/debug',
            '/debug/view',
            'view',
        ];
        yield 'route prefix including a subfolder before the base is known' => [
            null,
            ['@baseUrl' => '/'],
            '/api/debug',
            '/api/debug/view',
            'view',
        ];
        yield 'route prefix including a subfolder, path without it' => [
            null,
            ['@baseUrl' => '/'],
            '/api/debug',
            '/debug/view',
            null,
        ];
        yield 'route prefix equal to the base, debugger base tried first' => [
            null,
            ['@baseUrl' => '/api'],
            '/api',
            '/api/api/view',
            'view',
        ];
        yield 'route prefix equal to the base, stripped form' => [
            null,
            ['@baseUrl' => '/api'],
            '/api',
            '/api/view',
            'view',
        ];
        yield 'empty route prefix, empty path' => [
            null,
            null,
            '',
            '',
            '',
        ];
        yield 'empty route prefix, site root' => [
            null,
            null,
            '',
            '/',
            '',
        ];
        yield 'empty route prefix, any path' => [
            null,
            null,
            '',
            '/anything',
            'anything',
        ];
        yield 'empty route prefix under an alias base' => [
            null,
            ['@baseUrl' => '/api'],
            '/',
            '/api/view',
            'view',
        ];
    }

    /**
     * @return iterable<string, array{string|null, string, string, string, string, string}>
     */
    public static function uriPrefixes(): iterable
    {
        yield 'no URL generator' => [
            null,
            '/debug',
            '',
            '/debug',
            '/debug/view?tag=request-1&panel=db',
            '/debug/db-explain?tag=request-1&seq=3',
        ];
        yield 'application at the host root' => [
            '',
            '/debug',
            '',
            '/debug',
            '/debug/view?tag=request-1&panel=db',
            '/debug/db-explain?tag=request-1&seq=3',
        ];
        yield 'subfolder' => [
            '/api',
            '/debug',
            '/api',
            '/api/debug',
            '/api/debug/view?tag=request-1&panel=db',
            '/api/debug/db-explain?tag=request-1&seq=3',
        ];
        yield 'subfolder with trailing slashes' => [
            '/api/',
            '/debug/',
            '/api',
            '/api/debug',
            '/api/debug/view?tag=request-1&panel=db',
            '/api/debug/db-explain?tag=request-1&seq=3',
        ];
        yield 'nested subfolder with a custom route prefix' => [
            '/apps/shop',
            '/tools/debug',
            '/apps/shop',
            '/apps/shop/tools/debug',
            '/apps/shop/tools/debug/view?tag=request-1&panel=db',
            '/apps/shop/tools/debug/db-explain?tag=request-1&seq=3',
        ];
    }
}
