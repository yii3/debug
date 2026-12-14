<!-- markdownlint-disable MD041 -->
<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_dark.svg">
        <source media="(prefers-color-scheme: light)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg">
        <img src="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg" alt="Yii Framework" width="80%">
    </picture>
    <h1 align="center">Debug</h1>
    <br>
</p>
<!-- markdownlint-enable MD041 -->

<p align="center">
    <a href="https://github.com/yii3/debug/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii3/debug/build.yml?style=for-the-badge&label=PHPUnit&logo=github" alt="PHPUnit">
    </a>
    <a href="https://codecov.io/github/yii3/debug" target="_blank">
        <img src="https://img.shields.io/codecov/c/github/yii3/debug.svg?style=for-the-badge&logo=codecov&logoColor=white&label=Coverage" alt="Coverage">
    </a>
    <a href="https://dashboard.stryker-mutator.io/reports/github.com/yii3/debug/main" target="_blank">
        <img src="https://img.shields.io/endpoint?style=for-the-badge&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyii3%2Fdebug%2Fmain" alt="Mutation Testing">
    </a>
    <a href="https://github.com/yii3/debug/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii3/debug/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

<p align="center">
    <strong>Debugger and toolbar for Yii3 applications</strong><br>
    <em>Shared Debug Core UI, scoped CSS, light/dark mode, and application-registered extension panels</em>
</p>

<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="docs/images/home-dark.png">
        <source media="(prefers-color-scheme: light)" srcset="docs/images/home-light.png">
        <img src="docs/images/home-light.png" alt="Yii3 application with the debug toolbar">
    </picture>
</p>

> [!WARNING]
>
> **Development only.** Never enable the debugger in production. Keep access restricted to trusted development IPs and
> install production dependencies with `composer install --no-dev`.

## Features

<picture>
    <source media="(min-width: 768px)" srcset="https://raw.githubusercontent.com/yii3/debug/main/docs/svgs/features.svg">
    <img src="https://raw.githubusercontent.com/yii3/debug/main/docs/svgs/features-mobile.svg" alt="Feature overview: request history, logs and events, profiling, database, toolbar, and Inertia/Vite extensions" style="width: 100%;">
</picture>

## Quick start

### Installation

Requires PHP 8.3 or newer and a Yii 3 application using Yii Config Plugin. Version 0.2.0 is available as a stable
Composer release. The debugger is development-only runtime tooling, so keep it in the development dependency set:

```shell
composer require --dev "yii3/debug:^0.2"
```

The `^0.2` constraint selects stable releases from `0.2.0` up to, but not including, `0.3.0`. A stable Composer version
does not promise API compatibility with future 0.x minor lines.

The application must already provide the `yiisoft/router-implementation` and `yiisoft/db-implementation` virtual
packages. Keep its existing router and database driver; if either provider is absent, choose one that matches the
application before retrying installation.

### Integrate the application

Run the application with `APP_ENV=dev`. The debugger also accepts `debug` and `test`; it stays disabled when the runtime
environment is missing, unknown, or production. Setting the runner's configuration environment alone is not enough.

Rebuild the merged configuration after installing or updating the package:

```shell
composer yii-config-rebuild
```

Installation publishes configuration, but the application still owns its aggregate configuration groups, logger, and
middleware list. In an application built from the `yiisoft/app` template, two definitions connect the debugger. Spread
the merged middleware list before the application middleware in `config/web/di/application.php`:

```php
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Router\Middleware\Router;

'withMiddlewares()' => [[
    // DebugRouteMiddleware serves the debugger pages under /debug and answers 403 outside allowedIPs.
    // RequestCaptureMiddleware captures every other request from an address in allowedIPs and injects the toolbar into
    // its HTML responses; requests from any other address pass through uncaptured.
    ...($params['yiisoft/middleware-dispatcher']['middlewares'] ?? []),
    ErrorCatcher::class,
    Router::class,
]],
```

Build the logger from the merged targets in `config/common/di/logger.php`:

```php
use Psr\Log\LoggerInterface;
use Yiisoft\Definitions\ReferencesArray;
use Yiisoft\Log\{Logger, StreamTarget};

LoggerInterface::class => [
    'class' => Logger::class,
    '__construct()' => [
        // The package merges its `debug` target into this list. A hardcoded list leaves the Logs panel empty.
        'targets' => ReferencesArray::from(
            array_values($params['yiisoft/log']['targets'] ?? [StreamTarget::class]),
        ),
    ],
],
```

Every runner must also load the package groups, including `di-web` and `events-web`. The
[Getting started guide](https://github.com/yii3/debug/blob/main/docs/index.md) covers the groups and the checks that
prove a working integration. Installing the package or seeing it in the merge plan alone does not prove that the
debugger can resolve from the container or capture a request.

### Serve the application under a subfolder

Under a URL subfolder such as `/api`, the debugger follows the application base URL. Keep `routePrefix` at `/debug` and
open `/api/debug`. Tell the debugger the base in one of two ways:

```php
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Router\Middleware\Router;
use Yiisoft\Yii\Middleware\Subfolder;

// Option 1, config/web/di/application.php: an auto-detecting Subfolder BEFORE the debugger middleware list.
'withMiddlewares()' => [[
    Subfolder::class,
    ...($params['yiisoft/middleware-dispatcher']['middlewares'] ?? []),
    ErrorCatcher::class,
    Router::class,
]],

// Option 2, config/common/aliases.php: no Subfolder, for example with every route declared under the prefix.
'@baseUrl' => '/api',
```

> [!IMPORTANT]
>
> A `Subfolder` with an explicit `prefix` does not set `@baseUrl`, and one placed after the debugger middleware list
> reaches the debugger too late. Set `'@baseUrl' => '/api'` as well in both cases; otherwise the debugger pages are not
> served under the subfolder or request their assets from the host root. See
> [Serving the application under a subfolder](https://github.com/yii3/debug/blob/main/docs/configuration.md#serving-the-application-under-a-subfolder).

### Basic usage

Open an application page, expand the toolbar at the bottom, and select a panel chip to inspect the request. Use the Yii
chip for Configuration and the PHP chip for PHP info. Switch between light and dark themes from the toolbar, and press
`Escape` to close the drawer.

Open `/debug` to browse retained requests. Select two captures in History to compare request metrics and panel changes,
then open either capture for its details. Comparison shows structural counts without exposing panel values.

Console commands are captured too once the application sets `yii3/debug.console.enabled` to `true` for its console
runner: each run appears in History marked in the Console column, with its redacted command line and its exit code, and
opens on the Console panel. See
[Capturing console commands](https://github.com/yii3/debug/blob/main/docs/configuration.md#capturing-console-commands).

## Configuration

The debugger runs with its default options out of the box. See the
[configuration reference](https://github.com/yii3/debug/blob/main/docs/configuration.md) for options, collectors and
panels, provider integrations such as Inertia and Vite, database thresholds, and IDE links. See the
[application integration examples](https://github.com/yii3/debug/blob/main/docs/examples.md) for copyable container,
logger, middleware, and runner recipes.

## Security

The toolbar and debugger routes allow `127.0.0.1` and `::1` by default. Access checks use the direct client address, not
forwarded proxy headers. Add only trusted development addresses to `allowedIPs`; never expose the debugger publicly.

Request captures redact sensitive fields and URL query values; hand the same capture policy to a provider collector that
records user data, as the configuration reference shows. In Logs, the log message is not redacted; the PSR-3 context is
redacted by the capture policy; SQL diagnostics can include substituted query values. Console redaction covers the
Console panel and the rebuilt command line only: the console error listener of `yiisoft/yii-console` logs the exception
message as text, so a secret the Console panel shows as `[redacted]` reaches Logs as thrown. SQL, log text, dumps, and
mail content are raw diagnostics. Treat stored captures as sensitive, use synthetic data, and review them before
sharing. In the Events panel, context capture and source traces are disabled by default; this does not affect source
traces in Logs or Database. See
[Redaction scope](https://github.com/yii3/debug/blob/main/docs/configuration.md#redaction-scope).

## Documentation

Guides for integrating the debugger into a Yii 3 application, configuring it, and validating the package.

- 📚 [Getting started](https://github.com/yii3/debug/blob/main/docs/index.md)
- ⚙️ [Configuration reference](https://github.com/yii3/debug/blob/main/docs/configuration.md)
- 💡 [Application integration examples](https://github.com/yii3/debug/blob/main/docs/examples.md)
- 🖼️ [Panel screenshots](https://github.com/yii3/debug/blob/main/docs/screenshots.md)
- 🧪 [Testing guide](https://github.com/yii3/debug/blob/main/docs/testing.md)

The guides and the [API reference](https://yii2-framework.github.io/docs/extensions/yii3-debug/reference/) generated
from the PHPDoc in `src/` are published at <https://yii2-framework.github.io/docs/extensions/yii3-debug/>.

## AI assistance

AI agents: read the [documentation index](https://yii2-framework.github.io/docs/llms.txt) and fetch the Markdown version
of a page by appending `index.md` to its URL. The
[AI agents guide](https://yii2-framework.github.io/docs/project/ai-agents/) covers skill installation, client setup and
verification.

- 🤖 [`yii3-debug-integration` skill](https://github.com/yii3/debug/blob/main/docs/agents.md): installing, configuring,
  and troubleshooting `yii3/debug` in a Yii 3 application, including Yii Config Plugin groups, DI providers, logger
  targets, middleware, storage, collectors, and request-level verification.

The hosted Yii3 Debug documentation publishes this adapter; do not substitute the similarly named
`yii2-extensions/debug` guide or its Yii 2 module APIs. Match the guidance to the installed package files. If a hosted
source is unavailable or does not match, use the [repository guides](#documentation), the
[skill source](skills/yii3-debug-integration/SKILL.md), the source PHPDoc and the [changelog](CHANGELOG.md).

## Package information

[![PHP](https://img.shields.io/badge/%3E%3D8.3-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.3/en.php)
[![Yii3](https://img.shields.io/badge/Yii-3-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft)
[![Total Downloads](https://img.shields.io/packagist/dt/yii3/debug.svg?style=for-the-badge&logo=composer&logoColor=white&label=Downloads)](https://packagist.org/packages/yii3/debug)

## Project status

[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5D95.svg?style=for-the-badge&logo=github&logoColor=white)](https://github.com/yii3/debug/actions/workflows/static.yml)
[![Quality](https://img.shields.io/github/actions/workflow/status/yii3/debug/quality.yml?style=for-the-badge&label=Quality&logo=github)](https://github.com/yii3/debug/actions/workflows/quality.yml)
[![Code Style](https://img.shields.io/github/actions/workflow/status/yii3/debug/ecs.yml?style=for-the-badge&label=Code%20Style&logo=github)](https://github.com/yii3/debug/actions/workflows/ecs.yml)

## Security status

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/yii3/debug/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/yii3/debug)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/yii3/debug/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/yii3/debug/actions/workflows/security.yml)

## Benchmarks

[![Tally](https://img.shields.io/github/actions/workflow/status/yii3/debug/benchmark.yml?style=for-the-badge&label=Tally&logo=github)](https://github.com/yii3/debug/actions/workflows/benchmark.yml)
[![PHPBench](https://img.shields.io/github/actions/workflow/status/yii3/debug/benchmark.yml?style=for-the-badge&label=PHPBench&logo=github)](https://github.com/yii3/debug/actions/workflows/benchmark.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-1DA1F2.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)
[![Join our Subreddit](https://img.shields.io/badge/-Join%20our%20Subreddit-FF4500.svg?style=for-the-badge&logo=reddit&logoColor=white&labelColor=000000)](https://www.reddit.com/r/Yii2/)
[![Join on Telegram](https://img.shields.io/badge/-Join%20on%20Telegram-26A5E4.svg?style=for-the-badge&logo=telegram&logoColor=white&labelColor=000000)](https://t.me/yii_framework_in_english)

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)
