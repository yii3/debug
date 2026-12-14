<?php

declare(strict_types=1);

use Yii3\Debug\ExtensionRegistry;
use Yii3\Debug\Middleware\{DebugRouteMiddleware, RequestCaptureMiddleware, ToolbarOptions};
use Yii3\Debug\Panel\BuiltInPanelList;
use Yii3\Debug\ToolbarDataFactory;
use Yii3\Debug\Web\{DebugUrlGenerator, ToolbarRenderer};
use Yiisoft\Aliases\Aliases;
use Yiisoft\Definitions\DynamicReference;
use Yiisoft\NetworkUtilities\IpRanges;
use Yiisoft\Router\UrlGeneratorInterface;

if (!(require dirname(__DIR__) . '/enabled.php')) {
    return [];
}

/** @var array<string, mixed> $params */
$config = $params['yii3/debug'];

// Apply defaults after the recursive parameter merge so an explicit empty list stays empty.
$allowedIPs = array_key_exists('allowedIPs', $config) ? $config['allowedIPs'] : ['127.0.0.1', '::1'];

// IpRanges treats an empty list as unrestricted. Negate both address families instead.
$allowedIpRanges = new IpRanges($allowedIPs === [] ? [IpRanges::NEGATION_CHARACTER . IpRanges::ANY] : $allowedIPs);

return [
    ToolbarOptions::class => static fn(): ToolbarOptions => ToolbarOptions::fromParams($config),
    DebugUrlGenerator::class => static fn(
        ToolbarOptions $options,
        Aliases $aliases,
        UrlGeneratorInterface|null $urlGenerator = null,
    ): DebugUrlGenerator => new DebugUrlGenerator($options->routePrefix, $urlGenerator, $aliases),
    DebugRouteMiddleware::class => [
        '__construct()' => [
            'allowedIpRanges' => $allowedIpRanges,
        ],
    ],
    RequestCaptureMiddleware::class => [
        '__construct()' => [
            'allowedIpRanges' => $allowedIpRanges,
        ],
    ],
    ToolbarDataFactory::class => [
        'withExtensionPanels()' => [
            DynamicReference::to(
                static fn(
                    ExtensionRegistry $extensions,
                    BuiltInPanelList $builtInPanels,
                ): array => $extensions->panelsWithBuiltIns($builtInPanels->panels()),
            ),
        ],
    ],
    ToolbarRenderer::class => [
        '__construct()' => [
            'viewPath' => DynamicReference::to(
                static fn(Aliases $aliases): string => $aliases->get($config['viewPath']),
            ),
        ],
    ],
];
