<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

use PHPForge\Debug\Helper\SensitiveDataRedactor;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Collector\RequestCollectorTest} test cases.
 */
final class RequestCollectorProvider
{
    /**
     * @return iterable<string, array{array<string, string>, array<string, bool|string>}>
     */
    public static function clientFlagHeaders(): iterable
    {
        yield 'browser' => [
            ['User-Agent' => 'Mozilla/5.0'],
            [
                'isAjax' => false,
                'isFlash' => false,
                'isPjax' => false,
                'isSecureConnection' => false,
                'method' => 'GET',
            ],
        ];
        yield 'flash PJAX header' => [
            [
                'User-Agent' => 'Flash client',
                'X-Pjax' => 'true',
            ],
            [
                'isAjax' => false,
                'isFlash' => true,
                'isPjax' => false,
                'isSecureConnection' => false,
                'method' => 'GET',
            ],
        ];
        yield 'shockwave AJAX' => [
            [
                'User-Agent' => 'Shockwave player',
                'X-Requested-With' => 'XMLHttpRequest',
            ],
            [
                'isAjax' => true,
                'isFlash' => true,
                'isPjax' => false,
                'isSecureConnection' => false,
                'method' => 'GET',
            ],
        ];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function redactedHeaderValues(): iterable
    {
        yield 'text header' => [
            'X-Note',
            'token=note-secret',
            'token=' . SensitiveDataRedactor::PLACEHOLDER,
        ];
        yield 'URI header' => [
            'X-Callback-Uri',
            'https://example.test/callback?token=uri-secret&mode=fast',
            'https://example.test/callback?token=%5Bredacted%5D&mode=fast',
        ];
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function serverHeaderAliases(): iterable
    {
        yield 'URL suffix header' => [
            'X-Callback-URL',
            'HTTP_X_CALLBACK_URL',
            '/jump?token=url-secret&mode=fast',
            '/jump?token=%5Bredacted%5D&mode=fast',
        ];
        yield 'URI suffix header' => [
            'X-Callback-Uri',
            'HTTP_X_CALLBACK_URI',
            'https://example.test/callback?access_token=uri-secret',
            'https://example.test/callback?access_token=%5Bredacted%5D',
        ];
        yield 'location suffix header' => [
            'X-Return-Location',
            'HTTP_X_RETURN_LOCATION',
            '/back?token=location-secret&step=2',
            '/back?token=%5Bredacted%5D&step=2',
        ];
        yield 'origin header' => [
            'Origin',
            'HTTP_ORIGIN',
            'https://example.test/?token=origin-secret',
            'https://example.test/?token=%5Bredacted%5D',
        ];
        yield 'content location header' => [
            'Content-Location',
            'HTTP_CONTENT_LOCATION',
            '/stock?token=content-secret&sku=17',
            '/stock?token=%5Bredacted%5D&sku=17',
        ];
        yield 'link header' => [
            'Link',
            'HTTP_LINK',
            '<https://example.test/next?token=link-secret>; rel="next"',
            '<https://example.test/next?token=%5Bredacted%5D>; rel="next"',
        ];
        yield 'text header' => [
            'X-Note',
            'HTTP_X_NOTE',
            'token=note-secret; mode=fast',
            'token=' . SensitiveDataRedactor::PLACEHOLDER . '; mode=fast',
        ];
        yield 'header listed by the policy' => [
            'X-Tenant',
            'HTTP_X_TENANT',
            'tenant-secret',
            SensitiveDataRedactor::PLACEHOLDER,
        ];
    }
}
