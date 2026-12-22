<div align="center">
    <h1>Adminer Bridge</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/magnusvin/adminer-laravel-bridge"><img src="https://img.shields.io/packagist/v/magnusvin/adminer-laravel-bridge.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/magnusvin/adminer-laravel-bridge"><img src="https://img.shields.io/packagist/php-v/magnusvin/adminer-laravel-bridge.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/magnusvin/adminer-laravel-bridge"><img src="https://badge.laravel.cloud/badge/magnusvin/adminer-laravel-bridge?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/magnusvin/adminer-laravel-bridge/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/magnusvin/adminer-laravel-bridge/tests.yml?branch=main&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/magnusvin/adminer-laravel-bridge"><img src="https://img.shields.io/packagist/dt/magnusvin/adminer-laravel-bridge.svg?style=flat-square" alt="Total Downloads"></a>
</p>

A Laravel bridge for [Adminer](https://www.adminer.org/), the single-file database management tool by Jakub Vrána. This package wires Adminer into a Laravel app as a first-class route: sessions, cookies, and CSRF/auth all flow through Laravel's own stack instead of Adminer running as a bare standalone script, while still letting Adminer's own code run untouched.

## Requirements

- PHP 8.3+
- Laravel 12.x or 13.x
- [`vrana/adminer`](https://packagist.org/packages/vrana/adminer) 6.3.3 (installed automatically as a dependency, pinned to an exact version — see [Versioning](#versioning))

## Installation

You can install the package via Composer:

```bash
composer require magnusvin/adminer-laravel-bridge
```

You can publish the config file with:

```bash
php artisan vendor:publish --tag="adminer-bridge-config"
```

(`--tag="adminer-bridge"` publishes the same file — both tags are registered for convenience.) There are no views or public assets to publish: Adminer renders its own markup, and its static assets, `jush` syntax-highlighting files, and design themes are served dynamically through routes rather than copied into your app.

This is the published `config/adminer-bridge.php`:

```php
return [

    'route' => [
        'prefix' => 'adminer',
        'domain' => null,
        'middleware' => [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
        ],
    ],

    // e.g. 'web'; gates access to the Adminer route via Laravel's Authenticate middleware.
    'guard' => null,

    // Throttles the Adminer route using Laravel's own rate limiter. Disabled by default.
    'rate_limit' => [
        'enabled' => false,
        'max_attempts' => 60,
        'decay_minutes' => 1,
    ],

    // null defers to the app's own config('session.driver'); or force a specific
    // Laravel session driver (file, database, redis, ...) just for Adminer.
    'session_driver' => 'file',

    // Disables Adminer's cookie-based "remember me" persistence when false.
    'permanent_login' => true,

    // Shows a fixed, always-visible banner on every Adminer page - handy for
    // flagging a production database. Auto-detects from 'environments' below.
    'production_warning' => [
        'enabled' => null,
        'environments' => ['production'],
        'text' => 'You are viewing a production database',
        'color' => '#b91c1c',
        'position' => 'left', // 'top', 'bottom', or 'left'
    ],

    // Disables Adminer's outbound "new version available" check when false.
    'version_check' => false,

    // Disables jush (SQL/JS syntax highlighting) when false.
    'jush' => true,

    // null allows every bundled language. Restrict (and enforce server-side)
    // the language switcher to a specific set of codes, e.g. ['en'].
    'languages' => null,

    // null allows every bundled driver. Restrict (and enforce server-side)
    // the login driver dropdown, e.g. ['server', 'sqlite'].
    'drivers' => null,

    // null offers only the built-in light/dark styling. Restrict the design
    // switcher to a set of bundled theme names (folders under vrana/adminer's
    // designs/ directory, e.g. ['nette', 'dracula']).
    'themes' => null,

    // How each Adminer request runs: 'auto' (a fresh PHP process under
    // Laravel Octane, inline otherwise), 'inline', or 'process'. See
    // "Running under Laravel Octane" below.
    'isolation' => [
        'mode' => 'auto',
        'php' => null,
        'bootstrap' => null,
        'timeout' => 300,
        'max_response_bytes' => 64 * 1024 * 1024,
        'max_concurrent' => 2,
    ],
];
```

By default the Adminer UI is available at `/adminer`. Since Adminer handles its own login and there is no built-in gate, set `guard` (and/or wrap the route behind your own middleware via `route.middleware`) before exposing this in any environment reachable outside your team.

## Running under Laravel Octane

Adminer is a classic PHP script: it declares global functions, classes, and constants, writes its own headers and output, and calls `exit()`. That fits PHP-FPM, where every request gets a fresh process, but not a long-lived worker such as Laravel Octane (FrankenPHP, Swoole, RoadRunner), where one process serves many requests: the first Adminer page that renders without `exit()` leaves its declarations behind, and the next Adminer request in that worker dies with a fatal `Cannot redeclare … Adminer\connection()` error.

With `isolation.mode` on `'auto'` (the default), the bridge detects Octane the same way Laravel does, from the `LARAVEL_OCTANE` variable Octane's start commands set, and runs every Adminer request in a fresh PHP process instead:

- It starts PHP's built-in web server on a random loopback port with a small router script, forwards the request to it, and returns the child's status, headers, cookies, and body as a normal Laravel response. The built-in server is used rather than the plain CLI because the CLI discards every `header()` call.
- The child boots your application (`bootstrap/app.php`, or `isolation.bootstrap`), so Adminer's session still goes through the configured Laravel session handler and the route middleware runs once, in the worker.
- Nothing from the request reaches the command line or the environment. The child reads the request's context (client address, scheme, the cookies Laravel decrypted, and a random token) from its stdin exactly once, refuses any request without that token, and serves a single request before it is stopped.
- The response body is spooled to a temporary stream, not held in memory, up to `isolation.max_response_bytes` (64 MiB by default; a larger response, such as a big export, is answered with 502, so raise it if you need one), and sent once it is complete. A child that takes longer than `isolation.timeout` seconds (300 by default) is stopped and the request answered with 504. While it waits, PHP's own time limit (`max_execution_time`, which Octane sets for every request) is lifted to `isolation.timeout` plus 10 seconds and put back afterwards, so a fatal error at that limit cannot leave the child running. Putting the limit back restarts PHP's timer, so what the request does after the wait, sending the response included, gets the whole limit again: an Adminer request can take up to `isolation.timeout` plus that limit. A request the bridge cannot forward is answered with 400, and any other failure on the bridge's side with a plain 502 and logged with the child's output.
- At most `isolation.max_concurrent` processes (2 by default) run at once. A request beyond that is answered with 503 and `Retry-After: 5` at once, without starting PHP, so a burst of slow requests (a login to a server that does not answer, a long query) cannot fill the server with processes that each boot your application. Each slot is an atomic lock (`Cache::lock()`) in the default cache store, taken without waiting and released when the request ends, also after a failure or a timeout; a lock outlives `isolation.timeout` by 30 seconds, so a worker that dies holding one frees it anyway. The store must support locks and be shared by the workers the limit should cover: `file` on one server, `database` or `redis` across several (with `array`, each worker counts only itself). The `null` store's locks are always granted, so with it there is no limit at all, and nothing says so. The `file` store takes the lock on a slot's file without waiting (`LOCK_NB`), so a request that comes while another reads or releases that slot finds it taken for that moment, and when that happens to the last free slot, it gets 503 although a slot was free. With a store that has no locks, every Adminer request is answered with 502 and the reason is logged. Set `max_concurrent` to `0` or `null` for no limit.

`isolation.php` is the command that starts the child's PHP CLI. Left `null`, the bridge picks one of the running PHP's own build, in this order:

1. `PHP_BINARY`, when the worker is itself a CLI.
2. The `php` next to the running PHP's binaries (`PHP_BINDIR`), which is `/usr/local/bin/php` in the official FrankenPHP Docker images. There, FrankenPHP is linked against that same PHP, and its own `php-cli` command cannot start PHP's built-in web server.
3. Under FrankenPHP, when there is no such `php`, the worker's own binary as `/proc/self/exe php-cli`. That is the case for a static FrankenPHP binary, such as the Linux binaries from FrankenPHP's releases that Laravel Octane downloads: its `PHP_BINDIR` is `/bin`, with no `php` in it, but its embedded CLI does start the built-in web server, and the child then runs the same PHP version with the same extensions as the worker.

It never looks for a `php` in `PATH`, which may be another PHP version with other extensions than the worker's. Set `isolation.php` when none of these exists, or to choose another PHP, e.g. `['/usr/local/bin/php']`: on macOS, which has no `/proc/self/exe`; under an `open_basedir` that leaves out the paths above, since they are checked with `is_executable()`; or with a FrankenPHP build whose `php-cli` cannot start the built-in server (the child then exits before it listens, and the request is answered with 502 with the child's output in the log). With no command found, every Adminer request is answered with 502, and the log names the paths that were tried. The child starts with the running PHP's `memory_limit`, `post_max_size`, `upload_max_filesize` and `max_input_vars` rather than the CLI's `php.ini` values. Process mode needs `proc_open()` and is not supported on Windows.

Process mode is verified under Laravel Octane with FrankenPHP only. Adminer's own cookies are sent verbatim by the response's `sendHeaders()`, outside the header bag, so that `EncryptCookies` does not encrypt cookies Adminer reads raw; Octane's FrankenPHP client sends the response that way, but its Swoole and RoadRunner clients build the response from the header bag instead, so under those servers Adminer's cookies are not delivered and login does not stick. Use FrankenPHP, or set `isolation.mode` to `'inline'` with a server that gives each request a fresh process.

Under PHP-FPM, mod_php, or `php artisan serve`, `'auto'` keeps the original behaviour: Adminer is required inline. Set `isolation.mode` to `'inline'` or `'process'` to choose explicitly.

## Versioning

This package tracks [Adminer](https://www.adminer.org/)'s own release cycle instead of an independent semver line. A version has four segments:

```
6 . 0 . 1 . 2
└───┬───┘   └── this package's own patch counter
    └────────── the exact vrana/adminer release the package ships
```

- A bridge-only fix (no Adminer version change) bumps the last segment, e.g. `6.0.1.0` → `6.0.1.1`.
- A new Adminer release resets the last segment to `0` and adopts Adminer's version, e.g. `6.0.1.2` → `6.0.2.0`.

`vrana/adminer` is required at an **exact version**, so the mapping is a guarantee and not a convention: installing `6.0.1.*` of this package always gives you Adminer 6.0.1, never a minor or patch that arrived upstream after this bridge release was tested. Every Adminer release gets its own bridge release, so an upstream upgrade is always something you opt into.

### Choosing a constraint

The trade-off is how much of Adminer you let move on a `composer update`. The four segments make that a dial rather than a switch:

| Constraint | Adminer moves | Bridge fixes | Use when |
| --- | --- | --- | --- |
| `6.0.1.0` | never | never | you want a byte-identical install, pinned by the lock file anyway |
| `~6.0.1.0` | never | yes | **recommended** - bridge fixes only, Adminer frozen at 6.0.1 |
| `~6.0.1` | 6.0.x patches | yes | you want upstream security patches, no feature changes |
| `^6.0` | all 6.x | yes | you follow Adminer's 6.x line and read its changelog |

`6.0.1.*`, `6.0.*` and `6.*` are equivalent to rows two, three and four respectively, if you prefer wildcards.

Note that this is **not** ordinary semver: the first segment changes whenever upstream Adminer's does, not when this package breaks its own API. So `^6.0` does not mean "no breaking changes" - it means "any Adminer 6.x", and Adminer's minor releases do move things (6.1.0 renamed `logo.png` to `logo.svg`, for instance). Pick a row, then read the [CHANGELOG](CHANGELOG.md) before widening it - each entry summarises what changed upstream, links Adminer's own changelog, and calls out anything that changed in the bridge itself.

## Release automation

Releases are cut automatically. A scheduled workflow checks Packagist daily for a new stable `vrana/adminer`, and when it finds one it moves the pin, pushes the bump to an `adminer/<version>` branch, and waits for the full test matrix and the asset smoke test to finish on that branch. Only if everything is green does it fast-forward `main`, tag `<adminer version>.0`, and publish a release quoting Adminer's own changelog for that version. If anything is red it releases nothing and opens an issue, leaving the branch in place to pick up by hand.

The same workflow also chooses `vrana/jush`. Adminer carries jush as a Git submodule pinned to an exact commit, frequently ahead of the newest tagged jush release, and Composer can only depend on releases — so the constraint is set to the newest jush release that is not newer than the commit the pinned Adminer bundles. Getting that wrong is quiet: jush is served as static files, so a mismatched version still answers every request with a 200 and only misbehaves once the browser runs it.

`main` is protected against deletion and force-pushes, but not behind required review: the release workflow pushes to it directly, and on a personal repository GitHub Actions cannot be granted a ruleset bypass — that is an organisation-level feature. Requiring pull requests would therefore mean giving the workflow a deploy key or token of its own, trading a review gate for a long-lived credential in the repository's secrets. Pull-request CI runs on `pull_request` rather than `pull_request_target`, so a fork's code never runs with a write token or access to secrets, and every external contributor's run needs approval before it starts.

Automating this is only reasonable because of the exact pin: a new bridge release cannot reach anyone who did not choose a constraint wide enough to accept it, so tracking upstream quickly costs you nothing you did not opt into.

What the gate does and does not prove is worth knowing if you run a wide constraint. It covers this package's wiring — service provider, routes, middleware, config, publishing, session and cookie handling — and it covers asset serving from both ends: the test suite requires every static file the pinned Adminer ships to be served with a sane content type, and the smoke test renders a real page over HTTP and requires every asset Adminer links to to resolve. That second half exists because Adminer moved its asset paths in 6.0.1 and renamed its logo in 6.1.0, and a route test alone cannot see either. A reflection test also fails the build if an overridden method stops existing upstream, so a hook cannot silently die.

It does not connect to a database. Nothing behind Adminer's login — select, edit, export, SQL command — is exercised, and behaviour changes inside Adminer's own pages will pass the gate. Read Adminer's changelog, linked from every release, before widening your constraint across a version boundary.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing to Adminer Bridge! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [magnusvin](https://github.com/magnusvin)
- [Jakub Vrána](https://github.com/vrana) and [Adminer](https://github.com/vrana/adminer)'s contributors — this package is a Laravel bridge around their database tool and its bundled `jush` syntax highlighter, not a reimplementation of it
- [All Contributors](../../contributors)

## License

Adminer Bridge is open-sourced software licensed under the [MIT license](LICENSE.md). Adminer itself (`vrana/adminer`) and `vrana/jush` are separate upstream projects with their own licensing — see their respective repositories for details.
