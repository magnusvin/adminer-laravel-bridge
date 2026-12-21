<?php

declare(strict_types=1);

/**
 * Router for the PHP built-in web server that AdminerProcess starts for a
 * single Adminer request.
 *
 * The parent writes the request context to this process's stdin and closes
 * it, so the context can be read exactly once: the first request the server
 * receives gets it, and any later one reads an empty stdin and is refused.
 * The first request must also carry the random token from that context, so a
 * local process that reaches the loopback port first is refused too - and the
 * parent's own request then finds stdin empty and is refused with 403 as
 * well, rather than being served with a context someone else consumed.
 *
 * Never return false from here: the built-in server would then serve the
 * requested path as a file from its document root.
 */

use AdminerBridge\AdminerBridge\AdminerProcess;

// An error before Laravel's handler is installed goes to the process output,
// which the parent logs, never into the response.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$context = json_decode((string) file_get_contents('php://stdin'), true);
$token = $_SERVER['HTTP_X_ADMINER_BRIDGE_TOKEN'] ?? null;

unset($_SERVER['HTTP_X_ADMINER_BRIDGE_TOKEN']);

if (
    ! is_array($context)
    || ! is_string($context['token'] ?? null)
    || ! is_string($context['autoload'] ?? null)
    || ! is_string($token)
    || ! hash_equals($context['token'], $token)
) {
    http_response_code(403);

    return;
}

require $context['autoload'];

AdminerProcess::serveChild($context);
