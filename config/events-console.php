<?php

declare(strict_types=1);

use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleErrorEvent, ConsoleTerminateEvent};
use Yii3\Debug\Capture\DeferredCapture;
use Yii3\Debug\Collector\MailCollector;
use Yii3\Debug\Console\ConsoleCapture;
use Yiisoft\Mailer\Event\AfterSend;
use Yiisoft\Yii\Console\Event\ApplicationShutdown;

if (!(require __DIR__ . '/enabled.php')) {
    return [];
}

/** @var array<string, mixed> $params */
if (($params['yii3/debug']['console']['enabled'] ?? false) !== true) {
    return [];
}

$events = [
    ConsoleCommandEvent::class => [
        [ConsoleCapture::class, 'onCommand'],
    ],
    ConsoleErrorEvent::class => [
        [ConsoleCapture::class, 'onError'],
    ],
    ConsoleTerminateEvent::class => [
        [ConsoleCapture::class, 'onTerminate'],
    ],
];

// `yiisoft/yii-console` dispatches `ApplicationShutdown` after the command returned; without it the PHP shutdown
// fallback writes the capture.
if (class_exists(ApplicationShutdown::class)) {
    $events[ApplicationShutdown::class] = [
        [DeferredCapture::class, 'finalize'],
    ];
}

// `yiisoft/mailer` is optional; without it no `AfterSend` event is ever dispatched.
if (class_exists(AfterSend::class)) {
    $events[AfterSend::class] = [
        [MailCollector::class, 'collect'],
    ];
}

return $events;
