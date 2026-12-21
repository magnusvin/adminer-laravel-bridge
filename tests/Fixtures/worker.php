<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

/**
 * Handles the same Adminer request several times in one PHP process, the way
 * a Laravel Octane worker serves request after request, and prints one JSON
 * line per response. The tests run it as a process of its own, because the
 * failure it exists to show is a fatal error that would end the test run.
 *
 * Arguments: the request URI, the Cookie header, how many times to send it,
 * and "octane" to look like an Octane worker.
 */
require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $uri, $cookieHeader, $count, $runtime] = $argv;

// Octane's start commands put this in the server's environment.
if ($runtime === 'octane') {
    putenv('LARAVEL_OCTANE=1');
}

$app = require __DIR__.'/sqlite-bootstrap.php';
$kernel = $app->make(Kernel::class);

parse_str(strtr($cookieHeader, ['; ' => '&']), $cookies);

for ($attempt = 1; $attempt <= (int) $count; $attempt++) {
    $request = Request::create('http://localhost'.$uri, 'GET', [], $cookies, [], ['HTTP_COOKIE' => $cookieHeader]);

    // A server populates the superglobals for each request, and inline
    // Adminer reads them.
    $request->overrideGlobals();

    // Collects what is written, including what Adminer flushes itself.
    $body = '';
    ob_start(function (string $chunk) use (&$body): string {
        $body .= $chunk;

        return '';
    });
    $response = $kernel->handle($request);
    $response->sendContent();
    ob_end_clean();

    fwrite(STDOUT, json_encode([
        'attempt' => $attempt,
        'status' => $response->getStatusCode(),
        'response' => $response::class,
        'title' => preg_match('~<title>([^<]*)~', $body, $match) === 1 ? $match[1] : null,
    ])."\n");

    $kernel->terminate($request, $response);
}
