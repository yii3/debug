# Application integration examples

These examples extend an existing Yii 3 application. They do not create routes, database credentials, an event
dispatcher, asset services, or a writable runtime directory. Install the debugger and rebuild the merge plan as
described in [Getting started](index.md).

## Compose the runner groups

Keep the application's base groups and add Web groups to every intended HTTP aggregate in `config/configuration.php`:

```php
<?php

declare(strict_types=1);

return [
    'config-plugin' => [
        'params' => 'common/params.php',
        'params-site' => ['$params', '$params-web', 'site/params.php'],
        'params-api' => ['$params', '$params-web', 'api/params.php'],
        'di' => 'common/di/*.php',
        'di-site' => ['$di', '$di-web', 'site/di/*.php'],
        'di-api' => ['$di', '$di-web', 'api/di/*.php'],
        'di-providers' => 'common/di-providers.php',
        'di-providers-web' => '$di-providers',
        'di-providers-site' => '$di-providers-web',
        'di-providers-api' => '$di-providers-web',
        'events' => [],
        'events-site' => ['$events', '$events-web'],
        'events-api' => ['$events', '$events-web'],
        'bootstrap' => 'common/bootstrap.php',
        'bootstrap-web' => '$bootstrap',
        'bootstrap-site' => '$bootstrap-web',
        'bootstrap-api' => '$bootstrap-web',
    ],
    'config-plugin-options' => [
        'source-directory' => 'config',
    ],
];
```

`HttpApplicationRunner` reads only the provider and bootstrap groups passed to it; it does not merge `di-providers-web`
or `bootstrap-web` implicitly. Build the Site and API aliases from the Web aggregates so Web-specific providers and
bootstrap callbacks stay loaded. If the application already defines these keys, extend them instead of replacing
unrelated group members. Run `composer yii-config-rebuild` after changing this file.

## Configure application metadata and log targets

Add application-owned values in `config/common/params.php`. Named target keys allow the Yii Config Plugin merge to
retain the debugger target while the application adds its own:

The example adds the optional `FileTarget`. Install it with `composer require yiisoft/log-target-file`, or replace the
`file` entry with a target the application already provides.

```php
<?php

declare(strict_types=1);

use Yiisoft\Log\Target\File\FileTarget;

return [
    'yii3/debug' => [
        'application' => [
            'name' => 'Example application',
            'version' => '1.0',
        ],
    ],
    'yiisoft/log' => [
        'targets' => [
            'file' => FileTarget::class,
        ],
    ],
];
```

The package supplies the `debug` and `stream` targets. Reusing either key replaces that entry deliberately.

Build the logger from the final parameter array in `config/common/di/logger.php`:

```php
<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Yiisoft\Definitions\ReferencesArray;
use Yiisoft\Log\{Logger, StreamTarget};

/** @var array $params */

return [
    LoggerInterface::class => [
        'class' => Logger::class,
        '__construct()' => [
            'targets' => ReferencesArray::from(
                array_values($params['yiisoft/log']['targets'] ?? [StreamTarget::class]),
            ),
        ],
    ],
];
```

## Extend each middleware pipeline

Prepend the package list in every application definition that should capture requests. This example shows only the
relevant part of a Site definition:

```php
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Router\Middleware\Router;

'withMiddlewares()' => [[
    ...($params['yiisoft/middleware-dispatcher']['middlewares'] ?? []),
    ErrorCatcher::class,
    Router::class,
]],
```

Repeat the spread in an API pipeline only when that pipeline should capture requests and serve Debug endpoints. JSON
responses are captured but do not receive an HTML toolbar.

An application served under a URL subfolder such as `/api` can place an auto-detecting `Subfolder` before the spread
list; the debugger takes the base from the prefix `Subfolder` publishes:

```php
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Router\Middleware\Router;
use Yiisoft\Yii\Middleware\Subfolder;

'withMiddlewares()' => [[
    Subfolder::class,
    ...($params['yiisoft/middleware-dispatcher']['middlewares'] ?? []),
    ErrorCatcher::class,
    Router::class,
]],
```

Keep `routePrefix` at `/debug`; the debugger is then served at `/api/debug`. An application without `Subfolder`, or with
an explicit `Subfolder` prefix, sets `'@baseUrl' => '/api'` in its aliases instead or as well, which also places the
debugger assets under the subfolder; see
[Serving the application under a subfolder](configuration.md#serving-the-application-under-a-subfolder).

## Select the aggregates in the runner

The runner names must match the aggregates above:

```php
new HttpApplicationRunner(
    rootPath: $root,
    environment: $environment,
    bootstrapGroup: 'bootstrap-site',
    eventsGroup: 'events-site',
    diGroup: 'di-site',
    diProvidersGroup: 'di-providers-site',
    paramsGroup: 'params-site',
    nestedParamsGroups: ['params', 'params-web'],
    nestedEventsGroups: ['events', 'events-web'],
)->run();
```

Set `APP_ENV=dev` independently; the `environment` argument selects Yii Config Plugin overlays and does not enable the
debugger by itself.

## Capture console commands

The `yiisoft/app` template already composes the console groups the standard `ConsoleApplicationRunner` reads, and the
package `di-console` and `events-console` groups merge into them:

```php
'params-console' => ['$params', 'console/params.php'],
'di-console' => '$di',
'di-providers-console' => ['$di-providers'],
'events-console' => ['$events'],
```

Turn the capture on in `config/console/params.php`, and skip the commands that should not reach History:

```php
<?php

declare(strict_types=1);

return [
    'yii3/debug' => [
        'console' => [
            'enabled' => true,
            'skipCommands' => ['app:watch', 'queue:run'],
        ],
    ],
];
```

Rebuild the merge plan, then run a command with the same `APP_ENV`:

```shell
APP_ENV=dev ./yii app:import users.csv --token=secret
```

History marks the run in its Console column, with the line `yii app:import users.csv --token=[redacted]` and the exit
code as its status; opening it shows the Console panel. See
[Capturing console commands](configuration.md#capturing-console-commands) for what is captured and redacted.

## Next steps

- 📚 [Getting started](index.md)
- ⚙️ [Configuration reference](configuration.md)
- 🤖 [AI assistance](agents.md)
- 🧪 [Testing guide](testing.md)

[Back to documentation](../README.md#documentation)
