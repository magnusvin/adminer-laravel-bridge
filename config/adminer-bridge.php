<?php

declare(strict_types=1);
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;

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
    // null disables the gate (only route.middleware protects the route).
    'guard' => null,

    // Throttles the Adminer route using Laravel's own rate limiter (the same
    // mechanism as the framework's `throttle` middleware) - keyed by the
    // authenticated user if any, otherwise by IP address. Disabled by default.
    'rate_limit' => [
        'enabled' => false,
        'max_attempts' => 60,
        'decay_minutes' => 1,
    ],

    // null defers to the app's own config('session.driver'); or force a specific
    // Laravel session driver (file, database, redis, ...) just for Adminer.
    'session_driver' => 'file',

    // Disables Adminer's cookie-based "remember me" persistence when false.
    // The checkbox itself still renders (Adminer draws it via a raw echo that
    // isn't routed through an overridable hook) - this only disables the effect.
    'permanent_login' => true,

    // Shows a fixed, always-visible banner with the given text on every Adminer
    // page. null/'' text renders nothing even if enabled.
    //   - 'enabled' => null (default): auto-detect from 'environments' below via
    //     app()->environment(...).
    //   - 'enabled' => true/false: explicit override, ignoring the app environment.
    'production_warning' => [
        'enabled' => null,
        'environments' => ['production'],
        'text' => 'You are viewing a production database',
        'color' => '#b91c1c',
        'position' => 'left', // 'top', 'bottom', or 'left' (a small corner badge, doesn't overlay content)
    ],

    // Disables Adminer's "new version available" check (an outbound request to
    // adminer.org triggered client-side) when false.
    'version_check' => false,

    // Disables jush (SQL/JS syntax highlighting assets and script) when false.
    'jush' => true,

    // null allows every bundled language. Restrict the language switcher (and
    // enforce the restriction server-side) to a specific set of codes, e.g.
    // ['en']. An empty array or single-entry array hides the switcher entirely.
    'languages' => null,

    // null allows every bundled driver. Restrict the login driver dropdown (and
    // enforce the restriction server-side) to a specific set of driver ids, e.g.
    // ['server', 'sqlite'] ('server' is Adminer's own id for MySQL/MariaDB). A
    // single-entry array hides the dropdown and preselects that driver.
    'drivers' => null,

    // null offers only the built-in light/dark styling. Restrict the design
    // switcher to a set of bundled theme names (folder names under
    // vrana/adminer's designs/ directory, e.g. ['nette', 'dracula']).
    'themes' => null,

    // Adminer declares global functions, classes, and constants, writes its
    // own output, and calls exit(), so it can only run once per PHP process.
    //   - 'mode' => 'auto' (default): 'process' under Laravel Octane, where
    //     one worker process serves many requests, otherwise 'inline'.
    //   - 'mode' => 'inline': require Adminer inside the current request
    //     (PHP-FPM, mod_php, `php artisan serve`).
    //   - 'mode' => 'process': run every Adminer request in a fresh PHP
    //     process (PHP's built-in web server on a random loopback port) and
    //     return its response through Laravel.
    'isolation' => [
        'mode' => 'auto',

        // The command that starts a PHP CLI for 'process' mode, e.g.
        // ['/usr/local/bin/php']. null detects one of the running PHP's own
        // build: PHP_BINARY under the CLI, otherwise the "php" next to the
        // running PHP's binaries (the official FrankenPHP images ship one at
        // /usr/local/bin/php), and under a static FrankenPHP binary, which
        // has none, the binary's own `php-cli` command (/proc/self/exe, so
        // Linux only). It never looks for a "php" in PATH, which may be
        // another PHP version; set this when none of those exists.
        'php' => null,

        // The file the child process requires to get the application. null
        // uses the app's own bootstrap/app.php.
        'bootstrap' => null,

        // Seconds one Adminer request may take, including starting PHP. The
        // child is stopped and the request answered with 504 after that.
        'timeout' => 300,

        // The largest response body (exports included) passed back, in
        // bytes: 64 MiB. It is spooled to a temporary file rather than held
        // in memory, and sent only once it is complete; a larger response is
        // answered with 502, so raise this to export larger dumps.
        'max_response_bytes' => 64 * 1024 * 1024,

        // How many Adminer processes may run at once. A request beyond that
        // is answered with 503 and a Retry-After header without starting
        // PHP, so a burst of slow requests (a login to a server that does not
        // answer, a long query) cannot fill the server with processes that
        // each boot the application. Each slot is an atomic lock in the
        // default cache store, so the store must support locks and be shared
        // by the workers the limit should cover: file on one server, database
        // or redis across several (with array, each worker counts only
        // itself). 0 or null puts no limit on them.
        'max_concurrent' => 2,
    ],
];
