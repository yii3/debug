<?php

declare(strict_types=1);

use PHPForge\Debug\Storage\SnapshotStore;
use Yii3\Debug\{ConfigDataFactory, ExtensionRegistry};
use Yii3\Debug\Panel\{
    AssetPanel,
    BuiltInPanelList,
    ConsolePanel,
    DbPanel,
    DumpPanel,
    EventPanel,
    LogPanel,
    MailPanel,
    ProfilingPanel,
    RequestPanel,
    UserPanel,
};
use Yii3\Debug\Web\DebugPageRenderer;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Definitions\{DynamicReference, Reference};

if (!(require dirname(__DIR__) . '/enabled.php')) {
    return [];
}

/** @var array<string, mixed> $params */
$config = $params['yii3/debug'];

return [
    BuiltInPanelList::class => static fn(
        RequestPanel $requestPanel,
        LogPanel $logPanel,
        EventPanel $eventPanel,
        ProfilingPanel $profilingPanel,
        DbPanel $dbPanel,
        ConsolePanel $consolePanel,
        MailPanel $mailPanel,
        UserPanel $userPanel,
        DumpPanel $dumpPanel,
        AssetPanel $assetPanel,
    ): BuiltInPanelList => BuiltInPanelList::fromMap(
        [
            'request' => $requestPanel,
            'log' => $logPanel,
            'event' => $eventPanel,
            'profiling' => $profilingPanel,
            'db' => $dbPanel,
            'console' => $consolePanel,
            'mail' => $mailPanel,
            'user' => $userPanel,
            'dump' => $dumpPanel,
            'asset' => $assetPanel,
        ],
    ),
    ConfigDataFactory::class => [
        '__construct()' => [
            'application' => $config['application'],
        ],
    ],
    DebugPageRenderer::class => [
        '__construct()' => [
            'viewPath' => DynamicReference::to(
                static fn(Aliases $aliases): string => $aliases->get($config['viewPath']),
            ),
            'store' => Reference::to(SnapshotStore::class),
        ],
        'withExtensionPanels()' => [
            DynamicReference::to(
                static fn(
                    ExtensionRegistry $extensions,
                    BuiltInPanelList $builtInPanels,
                ): array => $extensions->panelsWithBuiltIns($builtInPanels->panels()),
            ),
        ],
    ],
];
