<?php

declare(strict_types=1);

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Storage\SnapshotStore;
use Psr\Container\ContainerInterface;
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Collector\{
    ConsoleCollector,
    DbCollector,
    DumpCollector,
    EventCollector,
    LogCollector,
    MailCollector,
    ProfilingCollector,
};
use Yii3\Debug\Console\ConsoleCapture;
use Yii3\Debug\ExtensionRegistry;
use Yii3\Debug\Middleware\ToolbarOptions;
use Yiisoft\Mailer\Event\AfterSend;

if (!(require __DIR__ . '/enabled.php')) {
    return [];
}

/** @var array<string, mixed> $params */
$debug = $params['yii3/debug'] ?? [];

if (($debug['console']['enabled'] ?? false) !== true) {
    return [];
}

$mailerInstalled = class_exists(AfterSend::class);

return [
    // A console capture has its own coordinator: the HTTP one also holds the Request, User, and Asset collectors.
    ConsoleCapture::class => static fn(
        LogCollector $logCollector,
        EventCollector $eventCollector,
        ProfilingCollector $profilingCollector,
        DbCollector $dbCollector,
        ConsoleCollector $consoleCollector,
        DumpCollector $dumpCollector,
        ExtensionRegistry $extensions,
        SnapshotStore $store,
        ToolbarOptions $options,
        DeferredCapture $deferredCapture,
        CapturePolicy $capturePolicy,
        ContainerInterface $container,
    ): ConsoleCapture => new ConsoleCapture(
        new CollectorCoordinator(
            $extensions->collectorsWithBuiltIns(
                [
                    $logCollector,
                    $eventCollector,
                    $profilingCollector,
                    $dbCollector,
                    $consoleCollector,
                    ...($mailerInstalled ? [$container->get(MailCollector::class)] : []),
                    $dumpCollector,
                ],
            ),
        ),
        $store,
        $options,
        $deferredCapture,
        $capturePolicy,
        $debug['console']['skipCommands'] ?? ConsoleCapture::DEFAULT_SKIP_COMMANDS,
    ),
    ExtensionRegistry::class => static fn(
        ContainerInterface $container,
    ): ExtensionRegistry => ExtensionRegistry::fromParams(
        $debug['collectors'] ?? [],
        $debug['panels'] ?? [],
        $container,
    ),
];
