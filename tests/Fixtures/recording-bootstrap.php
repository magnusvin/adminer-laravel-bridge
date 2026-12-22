<?php

declare(strict_types=1);

/**
 * bootstrap.php that first records what reached the child: its REQUEST_URI
 * and every HTTP_* server variable, as JSON in request.json next to the
 * config file the test wrote, so a test can see exactly which request line
 * and headers the parent forwarded.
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

return require __DIR__.'/bootstrap.php';
