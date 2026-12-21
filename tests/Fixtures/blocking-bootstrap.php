<?php

declare(strict_types=1);

/**
 * bootstrap.php held back until the test lets it go. It marks that this
 * child has started, so the request that started it holds a process slot,
 * then waits (at most 20 seconds) for a release file next to the config file
 * the test wrote.
 */
$directory = dirname((string) getenv('ADMINER_BRIDGE_TEST_CONFIG'));

touch($directory.'/started-'.getmypid());

for ($waited = 0; ! is_file($directory.'/release') && $waited < 20_000_000; $waited += 10_000) {
    usleep(10_000);
}

return require __DIR__.'/bootstrap.php';
