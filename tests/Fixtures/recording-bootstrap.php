<?php

declare(strict_types=1);

/**
 * bootstrap.php that first records what reached the child: its REQUEST_URI
 * and every HTTP_* server variable, as JSON in request.json next to the
 * config file the test wrote, so a test can see exactly which request line
 * and headers the parent forwarded. The PHP limits it started with and the
 * PHP_CLI_SERVER_WORKERS it inherited go to runtime.json next to it.
 */
$recorded = array_filter(
    $_SERVER,
    fn (mixed $value, int|string $name): bool => $name === 'REQUEST_URI' || str_starts_with((string) $name, 'HTTP_'),
    ARRAY_FILTER_USE_BOTH,
);

file_put_contents(
    dirname((string) getenv('ADMINER_BRIDGE_TEST_CONFIG')).'/request.json',
    json_encode($recorded, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
);

file_put_contents(
    dirname((string) getenv('ADMINER_BRIDGE_TEST_CONFIG')).'/runtime.json',
    json_encode([
        'ini' => array_combine(
            ['memory_limit', 'post_max_size', 'upload_max_filesize', 'max_input_vars'],
            array_map(ini_get(...), ['memory_limit', 'post_max_size', 'upload_max_filesize', 'max_input_vars']),
        ),
        'workers' => getenv('PHP_CLI_SERVER_WORKERS'),
        'marker' => getenv('ADMINER_BRIDGE_TEST_MARKER'),
    ], JSON_THROW_ON_ERROR),
);

return require __DIR__.'/bootstrap.php';
