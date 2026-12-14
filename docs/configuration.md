# Configuration reference

Override only the options you need in your application's parameters:

```php
return [
    'yii3/debug' => [
        'allowedIPs' => ['127.0.0.1', '::1'],
        'historySize' => 50,
        'routePrefix' => '/debug',
        'storage' => [
            'path' => '@runtime/debug',
            'mailPath' => '@runtime/debug/mail',
        ],
        'toolbar' => [
            'position' => 'bottom',
        ],
    ],
];
```

These are the defaults: local access only, up to 50 retained requests, captures stored under `@runtime/debug`, and the
`.eml` files of captured mail under `@runtime/debug/mail`. Changing `routePrefix` also changes the History URL, which
`Yii3\Debug\Middleware\DebugRouteMiddleware` serves directly. Both storage paths accept a registered Yii alias and share
`storage.dirMode` and `storage.fileMode`.

Choose a prefix that no application route or other debugger already owns. The debug route middleware runs before the
application router and claims every path at or below that prefix, including unknown subpaths.

`routePrefix` is relative to the application base URL: the URI prefix that the application's
`Yiisoft\Router\UrlGeneratorInterface` reports, or, when that prefix is empty, the `@baseUrl` alias. Every debugger URL
starts with that base followed by `routePrefix`, and both middlewares recognize the debugger path with or without the
base in front of it. A `routePrefix` that already starts with the base followed by `/`, such as `/api/debug` under
`/api`, is used without repeating the base; a `routePrefix` equal to the base is not, so `/api` under `/api` is served
at `/api/api`. At the host root, the base is empty and `routePrefix` is the full path. See
[Serving the application under a subfolder](#serving-the-application-under-a-subfolder).

`Yii3\Debug\Middleware\ToolbarOptions::fromParams()` reads `routePrefix`, `historySize`,
`database.excessiveCallerThreshold`, and the `toolbar` block once, and the container hands the same instance to both
middlewares, the toolbar payload, and the debugger pages. A key you declare with the wrong type fails at startup with an
`InvalidArgumentException` naming the key.

The package registers two middlewares in `yiisoft/middleware-dispatcher.middlewares`, in this order:

- `Yii3\Debug\Middleware\DebugRouteMiddleware` serves the debugger pages under `routePrefix` and answers `403 Forbidden`
  to a client outside `allowedIPs`.
- `Yii3\Debug\Middleware\RequestCaptureMiddleware` captures every other request from an allowed client and injects the
  toolbar into HTML responses. It passes the debugger pages through uncaptured, so an application that serves them
  itself can register it alone.

Both write a capture still pending from an earlier request before doing anything else, whichever of the two runs first.

Omit `allowedIPs` to allow only `127.0.0.1` and `::1`. An empty list denies both debugger access and HTTP capture. See
[Upgrading an empty IP allowlist](#upgrading-an-empty-ip-allowlist).

A debugger page is addressed as `{routePrefix}/view?tag=<tag>&panel=<id>`. The `config` panel renders the live
configuration of the running application, not a captured one, so it renders even for a tag that has left the history.
The `auto` panel opens Request for an HTTP capture, Console for a console command, and the live configuration otherwise,
a missing capture included. Any other registered panel answers `404 Not Found` when the capture is missing or does not
hold that panel, and an ID that no registered panel or stored capture knows answers `400 Bad Request`. The newer, older,
newest, and oldest links of the sidebar keep the open panel only for a capture that holds it, and open the automatic
panel of any other capture.

The `application` block is optional. Leave it out and the Configuration panel reads the name and version from the
Composer root package, the environment from `APP_ENV`, and the debug mode from `APP_DEBUG`; every key you declare wins
over the runtime value.

## Serving the application under a subfolder

The debugger follows the application base URL. On every request it reads the URI prefix that
`Yiisoft\Yii\Middleware\Subfolder` from `yiisoft/yii-middleware` publishes to the application URL generator and, when
there is none, the `@baseUrl` alias. Only a root-relative alias value counts: an undefined alias, an absolute URL, or a
protocol-relative URL leaves the base empty. `routePrefix` is relative to that base, so the default `/debug` is served
at `/api/debug` when the application runs under `/api`. You may also give `routePrefix` with the base already included,
such as `/api/debug`; the debugger does not repeat it.

With a `Subfolder` that detects the prefix itself, placed before the spread debugger middleware list, nothing else is
needed:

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

`Subfolder` strips the prefix from the request path, publishes it to the URL generator, and sets `@baseUrl`. The
debugger builds every link, the toolbar data endpoint, and the `X-Debug-Link` header on `/api/debug`, and History stores
the URL the client requested, prefix included.

An application that does not use `Subfolder`, for example one that declares all its routes under a prefix, receives
unstripped paths and publishes no URI prefix. Set the base in its aliases, which the Yii application templates keep in
`config/common/aliases.php`:

```php
return [
    // ...
    '@assetsUrl' => '@baseUrl/assets',
    '@baseUrl' => '/api',
];
```

The debugger is then served at `/api/debug`, and because the templates define `@assetsUrl` as `@baseUrl/assets`, the
debugger assets are requested under the subfolder as well. Debugger assets always follow the application's `@assetsUrl`
alias.

A `Subfolder` with an explicit `prefix` publishes the URI prefix but does not set `@baseUrl`. Set the alias to the same
value, or the debugger pages work while their assets are requested from the host root.

A `Subfolder` placed after the debugger middlewares leaves them with unstripped paths and, on a fresh process, no URI
prefix yet. It works when `@baseUrl` is set to the subfolder, because the debugger then takes the base from the alias.

## Registering collectors and panels

The debugger ships no collector or panel beyond its built-ins and names no provider package. Declare every collector and
panel your application wants under `yii3/debug.collectors` and `yii3/debug.panels`, keyed by the stable ID the class
reports from `id()`:

```php
return [
    'yii3/debug' => [
        'collectors' => [
            'cache' => ['class' => Acme\Debug\CacheCollector::class, 'enabled' => true],
        ],
        'panels' => [
            'cache' => ['class' => Acme\Debug\CachePanel::class, 'title' => 'Cache operations', 'icon' => 'db'],
        ],
    ],
];
```

An entry another package's configuration declares, such as the `inertia` entries `yii3/inertia` ships, is switched off
from the application params; disable both the collector and the panel:

```php
use PHPForge\Inertia\Debug\{InertiaCollector, InertiaPanel};

return [
    'yii3/debug' => [
        'collectors' => ['inertia' => ['class' => InertiaCollector::class, 'enabled' => false]],
        'panels' => ['inertia' => ['class' => InertiaPanel::class, 'enabled' => false]],
    ],
];
```

- The array key is the stable ID and must equal what the class returns from `id()`; a mismatch is rejected by name.
  Renaming a panel never changes that key, so stored captures and panel URLs stay stable.
- A collector entry accepts `class` and `enabled`. A panel entry accepts `class`, `title`, `icon`, `enabled`, and
  `position`. Any other key is rejected by name. A plain class string is the short form of `['class' => ...]`.
- `enabled: false` removes the entry without referencing its class, so an optional package that is not installed is not
  an error. Disabling a provider completely means disabling both its collector and its panel entry.
- `title` and `icon` override the provider defaults. Only panels built on `PHPForge\Debug\Panel` carry an override; a
  panel rendering its own presentation is rejected explicitly.
- `icon` is a Debug Core icon key matching `[a-z0-9][a-z0-9-]*`. An unknown key renders no icon.
- `position` orders the `Extensions` group ascending; entries without one follow, sorted by effective title and then by
  ID. Built-in panels keep their fixed order (History, Request, Logs, Events, Profiling, Database, Console, Mail, User,
  Dump, Assets) and reject `position`. An entry registered under a built-in ID, such as `console`, replaces that
  built-in.

An extension appears in the sidebar only when the selected request contains its data. Vite's **Production** label means
it is inspecting built assets in your development application, not that the debugger can run in production.

### Provider event listeners

Declare the listener of every provider collector in an `events-web` group, so the instance that captures the event is
the same container instance the debugger reads:

```php
use Acme\Cache\Event\CacheAccessed;
use Acme\Debug\CacheCollector;

return [
    CacheAccessed::class => [CacheCollector::class],
];
```

The container injects its `Psr\EventDispatcher\EventDispatcherInterface` into `PHPForge\Vite\Vite` and
`PHPForge\Inertia\Protocol`, so no further wiring is needed. Keep the debugger, Debug Core, and the provider packages up
to date together in the application's lock file.

### Provider packages

Vite and Inertia register through the same three groups as the `cache` example: `params` declares the collector and the
panel, `events-web` routes the provider event to the collector, and `di-web` builds a collector that needs the host
redaction policy.

`yii3/inertia` ships the Inertia entries in its own configuration groups, so an application using it adds nothing:

```php
// yii3/inertia config/params.php
'yii3/debug' => [
    'collectors' => ['inertia' => InertiaCollector::class],
    'panels' => ['inertia' => InertiaPanel::class],
],

// yii3/inertia config/events-web.php
ProtocolResultCreated::class => [InertiaCollector::class],

// yii3/inertia config/di-web.php, only when Debug Core is installed
InertiaCollector::class => static fn(CapturePolicy $policy): InertiaCollector
    => new InertiaCollector($policy->redact(...), $policy->redactUrl(...)),
```

Vite has no Yii3 adapter package, so the application declares it; `ViteCollector` needs no container definition:

```php
use PHPForge\Vite\Debug\{ViteCollector, VitePanel};
use PHPForge\Vite\Event\AssetsResolved;

// config/params.php
'yii3/debug' => [
    'collectors' => ['vite' => ViteCollector::class],
    'panels' => ['vite' => VitePanel::class],
],

// config/events-web.php
AssetsResolved::class => [ViteCollector::class],
```

Without the debugger installed the `yii3/debug` params are inert and the listener only buffers: a collector records
nothing until the debugger starts it.

### Redacting a provider capture

`PHPForge\Debug\Capture\CapturePolicy` holds the redaction rules the Request panel, the User identity, and the PSR-3
context of the Logs panel apply. The Inertia collector `yii3/inertia` declares already receives them. Hand the same
rules to an application-owned collector that captures user data, in the application's `di-web` group:

```php
use Acme\Debug\CacheCollector;
use PHPForge\Debug\Capture\CapturePolicy;

return [
    CacheCollector::class => static fn(CapturePolicy $capturePolicy): CacheCollector => new CacheCollector(
        $capturePolicy->redact(...),
    ),
];
```

## Redaction scope

The capture policy applies to:

- The Request panel: header values, query values, cookies, parsed and raw bodies, and the URLs in `QUERY_STRING`,
  `REQUEST_URI`, and URL-valued headers. A string `HTTP_*` server entry is the server copy of a request header and gets
  the same treatment as that header: it is replaced when the policy lists the header name, rewritten as a URL when the
  header carries one, and redacted as text otherwise. Other server entries are redacted by key only, so a value stored
  under an environment name the policy does not list is kept as received.
- The User identity attributes, and the PSR-3 context of each Logs row.
- The Console panel: the arguments and options of the command, the rebuilt command line, and `key=value` fragments of
  the exception message whose key is sensitive.

Everything else is a raw diagnostic, stored as the application produced it, whatever the panel's escaping or collapsed
details hide on screen:

- Log message text. The console error listener of `yiisoft/yii-console` formats the exception class, message, and
  location into the log message, so a secret the Console panel shows as `[redacted]` appears in Logs as thrown. Keep
  secrets out of exception messages, or sanitize the message in the application's own error listener.
- SQL text and query values in Database, Logs, Profiling, and the EXPLAIN response.
- Dumped values, including the values of sensitive-looking keys.
- Mail: the addresses, including Bcc, the subject, the body, the headers, and the stored `.eml` file.

Use synthetic data, disable the collectors you do not need, and never publish or share the capture directories.

## Upgrading an empty IP allowlist

Previously, an empty list passed to `IpRanges` allowed every address. A recursive parameter merge could instead keep the
default loopback addresses. Now `'allowedIPs' => []` denies every address, including loopback. Debugger routes return
`403 Forbidden`, and application requests proceed without a capture or toolbar.

To allow access and capture, list the trusted development IPs or CIDR ranges explicitly in `yii3/debug.allowedIPs`, for
example `'allowedIPs' => ['192.0.2.10', '2001:db8::/64']`. The package no longer adds loopback addresses to an explicit
list. Include them if needed, or omit the key for loopback access only.

## Upgrading to the Console panel

The built-in Console panel reserves the ID `console`. `Yii3\Debug\Panel\BuiltInPanelList::fromMap()` now requires a
`console` entry, even when console capture stays disabled, so the earlier nine-panel map fails with the message
`Built-in debug panel "console" is missing.` The package's own `BuiltInPanelList` definition already passes the entry;
an application that builds the list itself adds it:

```php
use PHPForge\Debug\Helper\Trace;
use Yii3\Debug\Panel\{BuiltInPanelList, ConsolePanel};

BuiltInPanelList::fromMap(
    [
        // ... the request, log, event, profiling, db, mail, user, dump, and asset panels.
        'console' => new ConsolePanel(Trace::create()),
    ],
);
```

Resolve `ConsolePanel` from the container instead when the application configures `traceLine` or `tracePathMappings`, so
the panel renders source links with the configured trace.

A collector or panel the application registers under `console` now replaces the built-in one instead of adding an
extension. `position` is rejected for a built-in ID, and only the built-in collector receives the command, its
exception, and its exit code. Rename such an entry together with the ID its classes return from `id()`, or replace the
built-in pair on purpose by registering both the collector and the panel under `console` without `position`; replacing
one side alone hands the other a payload it does not read.

## Upgrading from the extensions flags

The `extensions` block is gone, and `config/di-web.php` reads `collectors` and `panels` alone. The key is ignored, so an
application that still sets `yii3/debug.extensions` silently loses the captures of its application-owned extensions: no
collector, panel, or listener is wired for them.

Before:

```php
return [
    'yii3/debug' => [
        'extensions' => [
            'inertia' => true,
            'vite' => true,
        ],
    ],
];
```

After: delete the block. The `inertia` flag needs no replacement, because `yii3/inertia` declares the Inertia collector,
panel, and listener in its own configuration groups. Replace the `vite` flag with the Vite entries shown under
[Provider packages](#provider-packages). Declare application-owned extensions under `collectors` and `panels`, keyed by
the stable ID each class reports from `id()`, and their listeners in the application's `events-web` group.

### Upgrading a custom panel

`SummaryAwarePanelInterface`, `ContextAwarePanelInterface`, and `ContextAndSummaryAwarePanelInterface` are gone, with
their `renderWithSummary()`, `renderWithContext()`, and `renderWithContextAndSummary()` methods. A panel implements
`Yii3\Debug\Panel\ExtensionPanelInterface` alone, and its single `render()` receives a
`Yii3\Debug\Panel\PanelRenderInput` exposing `$input->payload`, `$input->context`, and `$input->summary`.

Before:

```php
use PHPForge\Debug\Panel\PanelRenderContext;
use Yii3\Debug\Panel\ContextAwarePanelInterface;

final class CachePanel implements ContextAwarePanelInterface
{
    public function render(array $payload): string
    {
        // renders without the debugger request context
    }

    public function renderWithContext(array $payload, PanelRenderContext $context): string
    {
        // renders with the debugger request context
    }
}
```

After, as a complete panel:

```php
use Yii3\Debug\Panel\{ExtensionPanelInterface, PanelRenderInput};

final class CachePanel implements ExtensionPanelInterface
{
    public function hasContent(array $payload): bool
    {
        return $payload !== [];
    }

    public function icon(): string
    {
        return 'db';
    }

    public function id(): string
    {
        return 'cache';
    }

    public function name(): string
    {
        return 'Cache';
    }

    public function render(PanelRenderInput $input): string
    {
        $operations = $input->payload['operations'] ?? [];

        // Reads $input->context or $input->summary as well when the presentation needs them.
        return sprintf(
            '<p>%d cache operations in %s</p>',
            is_array($operations) ? count($operations) : 0,
            htmlspecialchars($input->summary->url),
        );
    }
}
```

`Yii3\Debug\Web\PageWindow::single()` is gone; `PageWindow::paginate($rows, null, null)` keeps every row on one page.
`php-forge/vite` moved from `require` to `require-dev`, so an application registering the Vite panel installs the
package itself.

## Custom collectors and panels

A collector implements `PHPForge\Debug\CollectorInterface` — the single contract shared by the built-in collectors, the
provider packages, and application-owned code — and returns the payload to persist from `capture()`. A panel extends
`PHPForge\Debug\Panel` and turns that payload into a presentation. Register both under the same ID:

```php
return [
    'yii3/debug' => [
        'collectors' => ['cache' => Acme\Debug\CacheCollector::class],
        'panels' => ['cache' => ['class' => Acme\Debug\CachePanel::class, 'title' => 'Cache operations']],
    ],
];
```

`Yii3\Debug\ExtensionRegistry` also accepts instances at runtime:

```php
$registry = $registry
    ->withCollector(new Acme\Debug\CacheCollector())
    ->withPanel(new Acme\Debug\CachePanel());
```

Collectors declare their own ID; the registry rejects an empty or duplicate one, and reports the IDs the configuration
removed through `disabled()`, which a host tells apart from an ID it never knew.

## Capture lifecycle

`RequestCaptureMiddleware` runs the request with the collectors active, but it does not write the snapshot when the
pipeline returns. Instead it hands a finalizer to `Yii3\Debug\Capture\DeferredCapture`, and the capture is written when
the application dispatches `Yiisoft\Yii\Http\Event\ApplicationShutdown`. That event is the last step of the Yii HTTP
runner, after the response is emitted and after the `AfterEmit` listeners of `yiisoft/log` and `yiisoft/profiler` have
flushed.

Deferral is what keeps three kinds of work in the snapshot:

- Queries issued while `Yiisoft\DataResponse\DataResponse` renders the view lazily, which happens only when the body is
  read.
- Log messages and profiler spans flushed at `AfterEmit`. The debugger registers its own profiler target, so spans the
  profiler moved out of memory on flush still reach the Profiling and Logs panels.
- Events dispatched after `RequestCaptureMiddleware` returned, such as `AfterRequest` and `AfterEmit`.

This requires the application to merge the package's `events-web` configuration group, which the Yii HTTP runner loads.
Rebuild the merged configuration after installing or updating the package:

```shell
composer yii-config-rebuild
```

Then confirm that the application's merge plan (`config/.merge-plan.php` unless `config-plugin-options.merge-plan-file`
says otherwise) lists `yii3/debug/config/events-web.php` under `events-web`.

If the application never dispatches that event — a custom runner or a fatal error during emission — a PHP shutdown
function registered with the first capture writes it instead, so a request is never lost. Console commands have their
own lifecycle; see [Capturing console commands](#capturing-console-commands).

The capture is armed before the request handler runs, so a script that ends inside the handler, through `exit`, `dd()`,
or a fatal error, is still written at shutdown, as the Yii2 debugger does. It carries what was collected until then, the
matched route, and the status code PHP is about to send; the response headers are empty because the application never
returned a response. A handler that throws still drops its capture, so the application failure stays primary.

Without a collector coordinator there is nothing to defer, and the fallback summary is written inside the pipeline as
before.

## Capturing console commands

Console capture is opt-in. Enable it in the parameters the console runner loads, for example `config/console/params.php`
in the `yiisoft/app` template:

```php
return [
    'yii3/debug' => [
        'console' => [
            'enabled' => true,
            'skipCommands' => ['app:watch'],
        ],
    ],
];
```

The package publishes the console wiring in the `di-console` and `events-console` groups, which return an empty array
while `console.enabled` is `false`. The standard `ConsoleApplicationRunner` of `yiisoft/yii-runner-console` reads groups
with those names by default; a runner given other group names must include both. The console runner must also load the
package `params`, `di`, and provider groups, as the `yiisoft/app` template does through `params-console`, `di-console`,
and `di-providers-console`, so the Events panel sees the decorated dispatcher.

`Yii3\Debug\Console\ConsoleCapture` listens to the Symfony console events. When a command starts, it starts the console
collectors: Logs, Events, Profiling, Database, Console, Mail when `yiisoft/mailer` is installed, Dump, and the
collectors the application registers under `collectors`. The Request, User, and Asset Bundles collectors are not part of
a console capture. When the command ends, the capture is handed to `Yii3\Debug\Capture\DeferredCapture` and written when
`yiisoft/yii-console` dispatches its `ApplicationShutdown` event, after the logger flush of the console terminate event.
When Symfony rethrows an error after termination, the capture uses the exit code derived from the exception. For normal
completion or a suppressed error, it reads the terminate event when the capture is written, after later listeners have
had a chance to change the exit code.

The stored exit code is the command result the console application reports, not the status the process exits with. An
application that lets a command exception propagate, for example with `setCatchExceptions(false)`, hands it to the
console runner, and the `ConsoleApplicationRunner` of `yiisoft/yii-runner-console` then exits with its own code (`1`),
while History and the Console panel keep the code derived from the exception.

Timing is measured for the process: the row starts at the process start (`REQUEST_TIME_FLOAT`), and its duration and
peak memory, like those of the Profiling panel, cover everything the process did until the capture is written. A process
that runs several captured commands, such as a test harness reusing one application, reports for each command the time
and peak memory since the process started.

The Console panel is laid out like the Request panel: an overview with the command line, the exit code, the command
name, the handler class, the duration, the user, the peak memory, and the working directory, the exception the command
threw with the source locations it passed through, and the arguments by name and the options passed on the command line.
The process environment, `$_SERVER`, and the command output are never captured. The capture is stored under the method
`CONSOLE`. In History, the row is marked with `Yes` in the Console column, whose filter narrows the grid to console runs
or to HTTP requests, and its Method cell stays empty; it shows the command line as its URL and the exit code as its
status: `0` is shown as a success pill and any other code as a danger pill on a critical row. The IP column holds the
name of the user the process runs as when `ext-posix` is available, and stays empty otherwise. Opening the row lands on
the Console panel.

The command line is rebuilt from the bound input instead of the process arguments: the base name of the entry script,
the registered command name, every argument, including the defaults of the arguments not passed, and each option passed
on the command line, including shortcuts combined in one token such as `-vt3`, always in its long form. Arguments and
options are redacted by name with the same `PHPForge\Debug\Capture\CapturePolicy` the other panels use: for a `password`
option with the shortcut `p`, `--password=secret`, `--password secret`, `-p secret`, and `-vpsecret` are all stored as
`--password=[redacted]`. A secret passed under a name the policy does not list is stored as typed; add that name to the
policy keys.

`skipCommands` holds the command names that start no collector and are never captured. A pattern may use `*` for any
sequence of characters and is matched against the name the command is registered under, not against an alias or an
abbreviation. The defaults skip `help`, `list`, `completion`, `_complete`, `serve`, and the queue listeners
(`queue:listen*`). The standard runner merges the application entries with the defaults.

Only the outermost command is captured; a command started from another command belongs to the capture of the command
that started it. An error raised before any command starts, such as an unknown command name, is not captured. A command
given an invalid option or argument is captured with exit code `1` and that error, because the console application
starts the command before it validates the input. A command that ends the script through `exit`, `dd()`, or a fatal
error is still written at PHP shutdown; PHP does not report the status passed to `exit`, so its exit code is `255` after
a fatal error and `0` otherwise. A process killed by a signal the console application does not handle writes nothing.

The Console panel stores the exception class, message, origin, and stack frames, but not the stack-trace text PHP
renders, because that text repeats call arguments such as a rejected option value. An exception message is stored as
thrown, apart from `key=value` fragments whose key the capture policy treats as sensitive. That redaction covers the
Console panel and the rebuilt command line only: the application's console error listener logs the message unredacted
into Logs. See [Redaction scope](#redaction-scope).

Console captures share `storage.path` and `historySize` with the HTTP captures, so frequent commands rotate requests out
of History. Run the commands as the user the Web server runs as, or adjust `storage.dirMode` and `storage.fileMode`,
because the default modes let only the owner read a capture. Add long-running commands, such as workers, to
`skipCommands`: a captured command keeps every log message, event, and query in memory until it ends. The debugger log
and profiler targets keep messages only while a capture is collecting, so a skipped command, or a console process that
never enables the capture, retains none of them.

## Automatic wiring

The debugger attaches itself to the services the application already declares, so no development-only DI override is
needed.

- `Psr\EventDispatcher\EventDispatcherInterface` is decorated by `Yii3\Debug\DebugServiceProvider`, published in the
  `di-providers` and `di-providers-web` groups. The application definition is kept; the provider only wraps what it
  resolves to.
- `Yiisoft\Assets\AssetLoaderInterface` is decorated by the same provider, so every bundle the application loads reaches
  the Asset Bundles panel. The definition `yiisoft/assets` publishes in the `di` group is kept; the provider only wraps
  what it resolves to.
- The `bootstrap` group attaches the application logger to `Yiisoft\Db\Connection\ConnectionInterface` when the
  connection accepts a logger. Independently, it instruments a PDO-backed connection that accepts a profiler with the
  debugger profiler. Each operation is skipped when its required service or capability is absent; an application without
  a connection remains valid.

- `Yiisoft\Mailer\Event\AfterSend` reaches `Yii3\Debug\Collector\MailCollector` from the `events-web` group when
  `yiisoft/mailer` is installed; without it the Mail collector is not registered and the Mail panel never appears. The
  mailer dispatches the event only when it receives the application `Psr\EventDispatcher\EventDispatcherInterface`,
  which the `yiisoft/mailer-symfony` definition gets through autowiring. With that adapter installed, the body, headers,
  and stored file come from the Symfony email it sends, as in the Yii2 debugger. Each message is stored under
  `storage.mailPath`, downloaded from `{routePrefix}/download-mail?file=<name>`, and deleted when its capture leaves the
  history. Only a name the debugger generates is served or deleted, and only as a regular file directly inside that
  directory: a lease, a symbolic link, or any other file there is never served, removed, or reconciled. The Mail column
  of History counts the messages sent, like the Mail panel; a message whose file could not be stored keeps its panel row
  without a file, and the store logs a warning through the application logger, which then appears in Logs. Each process
  holds an empty `.lease` file locked until its capture is published or abandoned. Before publishing, the writer lists
  the mail files and checks which leases still protect them. After publication it deletes unprotected files at least a
  day old that the committed manifest does not reference. A lease that cannot be inspected still protects its files. An
  unlocked lease left by a dead process is removed once it is a day old.
- `Yiisoft\User\CurrentUser` is read by `Yii3\Debug\Collector\UserCollector` when `yiisoft/user` is installed; without
  it the User collector is not registered and the User panel never appears, and a container that defines no current user
  records nothing. The identity is read when the response leaves the application, before the session closes. A guest
  request shows the panel empty state and a `Guest` toolbar metric; a signed-in one shows the user ID, as in the Yii2
  debugger. Identity keys the capture policy lists (such as `password_hash` and `auth_key`) are stored redacted, also
  inside nested arrays and objects. A failure while reading the identity never breaks the request; it is recorded as a
  User panel failure instead. When the container defines `Yiisoft\Rbac\ManagerInterface` (`yiisoft/rbac`), the roles and
  permissions assigned to the user are listed too; a manager that fails is ignored, so the identity stays inspectable.
- The `yiisoft/var-dumper` default handler is decorated by `Yii3\Debug\Collector\DumpCollector` while a request is
  captured, so `VarDumper::dump()` and the `d()`, `dump()`, and `dd()` helpers keep printing through the handler the
  application set, and each value also appears in the Dump panel with the file and line that dumped it. The previous
  handler is restored when the capture ends, unless the application replaced it during the request. When
  `symfony/var-dumper` is installed and loaded first (Codeception and PsySH require it), the global `dump()` and `dd()`
  are Symfony's and are not captured; `d()` and `VarDumper::dump()` still are.

Both groups must belong to the provider and bootstrap groups the application runner loads, and the decorations are
idempotent, so an application wiring the connection itself keeps working.

The User panel reads the identity attributes from the first source that returns an array: a public `toArray()`, then
`jsonSerialize()`, then the public properties. An identity that wraps an entity exposes none of its own, so give the
collector a reader in `user.identityData`:

```php
use App\Identity\UserIdentity;

return [
    'yii3/debug' => [
        'user' => [
            'identityData' => static fn(UserIdentity $identity): array => [
                'id' => $identity->getId(),
                ...get_object_vars($identity->user),
            ],
        ],
    ],
];
```

Database capture still requires a Yii DB 2 driver. EXPLAIN supports MySQL, SQLite, and PostgreSQL and requires the
application's `Yiisoft\Db\Connection\ConnectionInterface` binding to match the captured queries. Leave EXPLAIN
unconfigured when one binding cannot represent all captured connections.

## Logger targets

`Psr\Log\LoggerInterface` is not decorated. The debugger merges its `debug` target, and a `stream` target, into
`yiisoft/log.targets`, so the application must build its logger from `$params['yiisoft/log']['targets']`. The
`yiisoft/app` template already builds the logger this way; see the complete
[logger definition](examples.md#configure-application-metadata-and-log-targets).

The package defines `Yii3\Debug\Log\DebugLogTarget` and `Yii3\Debug\Profiling\DebugProfilerTarget` as capture-only
targets: they keep messages from the start of a capture until it is written, and drop every message outside a capture.
The targets join the logger and the profiler of every runner, including a console runner without command capture, so a
worker process does not accumulate messages. A target constructed directly, without `captureOnly: true`, keeps every
message until it is reset.

An application that hardcodes its target list keeps working, but its Logs panel stays empty. A template that relies on
the `?? [StreamTarget::class]` fallback needs no parameters of its own: the merged key bypasses that fallback, yet it
already carries a `stream` target beside the debugger's. Declare targets under the same key to add your own, or to
replace a merged one under the same name:

The example adds the optional `FileTarget`. Install it with `composer require yiisoft/log-target-file`, or replace the
`file` entry with a target the application already provides.

```php
use Yiisoft\Log\Target\File\FileTarget;

return [
    'yiisoft/log' => [
        'targets' => [
            'file' => FileTarget::class,
        ],
    ],
];
```

## IDE links

Source traces use `ide://` links by default. Set `traceLine` to `false` for plain file names and line numbers, or
provide your editor's URL template in the `yii3/debug` parameters:

```php
'traceLine' => '<a href="phpstorm://open?file={file}&line={line}">{text}</a>',
```

For containers or remote environments, map captured paths to your local project:

```php
'tracePathMappings' => ['/var/www/html' => '/home/developer/projects/app'],
```

## Next steps

- 📚 [Getting started](index.md)
- 💡 [Application integration examples](examples.md)
- 🧪 [Testing guide](testing.md)

[← Back to documentation](../README.md#documentation)
