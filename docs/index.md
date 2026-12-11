# Getting started

Yii3 Debug is a development-only adapter around the framework-neutral `php-forge/debug` contracts and
`php-forge/debug-core` storage and UI. The package publishes Yii Config Plugin groups, but the application still owns
the aggregate groups loaded by each runner, the logger definition, and each middleware pipeline.

## Requirements

- PHP 8.3 or later.
- Composer and `yiisoft/config` 1.6 or later.
- A Yii 3 HTTP application using `yiisoft/di` and an HTTP runner that loads Yii Config Plugin groups.
- For the optional console command capture, `yiisoft/yii-console` with a console runner that loads the same groups.
- Application-selected providers for the `yiisoft/router-implementation` and `yiisoft/db-implementation` virtual
  packages.
- A writable runtime directory outside the public Web root.

Version 0.1.0 is available as a stable Composer release. The debugger remains development-only runtime tooling, so
install it in the development dependency set:

```bash
composer require --dev "yii3/debug:^0.1"
composer yii-config-rebuild
```

The `^0.1` constraint selects stable releases from `0.1.0` up to, but not including, `0.2.0`. A stable Composer version
does not promise API compatibility with future 0.x minor lines.

Keep the application's existing router and database driver. If Composer reports a missing virtual implementation, choose
a provider that matches the application, such as `yiisoft/router-fastroute` for FastRoute or the appropriate Yii DB
driver. Do not add SQLite or another driver merely to silence dependency resolution.

Run the application with `APP_ENV=dev`, `APP_ENV=debug`, or `APP_ENV=test`. The runner's own `environment` argument does
not set `APP_ENV`. Unknown, empty, and production values make every package configuration group return an empty array.

## Load every integration group

The package declares these groups in `composer.json`:

| Package group                       | Package responsibility                                  | Application responsibility                               |
| ----------------------------------- | ------------------------------------------------------- | -------------------------------------------------------- |
| `params`                            | Options, aliases, log targets, middleware IDs, profiler | Include `$params` in the runner's parameter group        |
| `di`                                | Collectors, storage, panels, toolbar, database services | Include `$di` in the runner's definition group           |
| `di-web`                            | Application collector and panel registry                | Include `$di-web` in each intended HTTP definition group |
| `di-providers` / `di-providers-web` | Dispatcher and asset-loader decorators                  | Load the matching provider aggregate before resolution   |
| `bootstrap`                         | Optional Yii DB connection instrumentation              | Include `$bootstrap` in the runner's bootstrap group     |
| `events-web`                        | Deferred finalization and optional mail capture         | Include `$events-web` in the runner's Web event group    |
| `di-console`                        | Console capture and its collectors, once enabled        | Load it in the console runner's definition group         |
| `events-console`                    | Console command listeners, once enabled                 | Load it in the console runner's event group              |

For an application with Site and API runners, compose each aggregate explicitly. The
[application integration examples](examples.md#compose-the-runner-groups) show complete Site and API group definitions.

Pass those exact aggregate names to the corresponding `HttpApplicationRunner`. Loading the package's provider from both
provider groups is safe because its decorations are idempotent, but one provider aggregate per runner is enough.

After rebuilding configuration, inspect the application's merge plan. It should list `yii3/debug` under `params`, `di`,
`di-web`, one loaded provider group, `bootstrap`, and `events-web`, and under `di-console` and `events-console`. A
merge-plan entry proves discovery only; it does not prove that the application runner consumes the aggregate.

The two console groups return an empty array until the application sets `yii3/debug.console.enabled` to `true`. The
standard `ConsoleApplicationRunner` reads groups named `di-console` and `events-console` by default, so the switch is
what makes the console capture opt-in. See [Capturing console commands](configuration.md#capturing-console-commands).

The standard Yii HTTP runner applies `Yiisoft\Config\Modifier\ReverseMerge` to its event groups and then
`Yiisoft\Config\Modifier\RecursiveMerge` to its parameter and event groups, including the nested groups. If a custom
bootstrap constructs `Yiisoft\Config\Config` directly, apply both modifiers in that order to the same group names so
nested targets and listeners merge with the standard precedence instead of colliding or replacing one another.

## Build the logger from merged targets

The debugger does not replace `Psr\Log\LoggerInterface`. It contributes `debug` and `stream` entries under
`yiisoft/log.targets`. The application logger must resolve that merged list as shown in the
[logger example](examples.md#configure-application-metadata-and-log-targets).

Add application targets under the same parameter key. A matching named key replaces that target; a new key adds one. A
hardcoded constructor list keeps application logging alive but leaves the debugger's Logs panel empty.

## Include both debugger middlewares

The package contributes `DebugRouteMiddleware` followed by `RequestCaptureMiddleware` under
`yiisoft/middleware-dispatcher.middlewares`. Spread the merged list before the application middleware in every pipeline
that should expose `/debug` and capture requests. See the
[middleware pipeline example](examples.md#extend-each-middleware-pipeline).

Under a URL subfolder, the debugger follows the application base URL: the URI prefix that
`Yiisoft\Yii\Middleware\Subfolder` publishes or, without one, the `@baseUrl` alias. Place an auto-detecting `Subfolder`
before the spread list, or set `@baseUrl` to the subfolder. See
[Serving the application under a subfolder](configuration.md#serving-the-application-under-a-subfolder).

`DebugRouteMiddleware` serves the debugger directly; no application route is required. A second HTTP pipeline that does
not spread the merged list still loads the package definitions, providers, bootstrap callbacks, and listeners but does
not serve Debug pages or capture requests. Treat that as an intentional per-pipeline choice, not a working global
integration.

## Keep the application's services

`DebugServiceProvider` decorates the application's `Psr\EventDispatcher\EventDispatcherInterface` and
`Yiisoft\Assets\AssetLoaderInterface` definitions. It does not own either service. Register the application services
normally and load the provider group before either one is first resolved.

The bootstrap callback attaches the application logger to an existing `Yiisoft\Db\Connection\ConnectionInterface` when
that connection accepts a logger. Independently, it attaches the debugger profiler when the connection is PDO-backed,
accepts a profiler, and the profiler resolves. Applications without a database remain valid. `events-web` finalizes the
capture on `ApplicationShutdown`; a shutdown fallback handles runners that never dispatch that event, but normal Yii
HTTP applications should keep the listener group so late logs, spans, and lazy queries reach the snapshot.

The default storage is `@runtime/debug`, with captured mail under `@runtime/debug/mail`. Ensure the application's alias
configuration defines writable `@runtime` and `@vendor` paths. Keep both outside the public Web root.

## Verify a request, not only configuration

- Confirm the installed package path, version, and selected reference with `composer show yii3/debug`,
  `vendor/composer/installed.php`, and `composer.lock`. Inspect a symlinked checkout's current `HEAD` and files too.
- Rebuild and inspect the merge plan, then confirm each runner names aggregates that contain the package groups.
- Resolve the logger, dispatcher, asset loader, storage, registry, and both middleware classes from the application
  container. The dispatcher and asset loader should be decorated, not replaced at the definition site.
- Make an allowed HTML request and verify that the response contains the toolbar. Open `/debug`, find the request in
  History, open it, and confirm its Logs panel contains a known non-sensitive entry.
- Verify that an unlisted client receives `403 Forbidden` for a Debug URL and that a production process has no debugger
  definitions or middleware.

## Next steps

- ⚙️ [Configuration reference](configuration.md)
- 💡 [Application integration examples](examples.md)
- 🖼️ [Panel screenshots](screenshots.md)
- 🤖 [AI assistance](agents.md)
- 🧪 [Testing guide](testing.md)

[Back to documentation](../README.md#documentation)
