<?php

declare(strict_types=1);

// The test stops this child afterwards if the parent never did.
file_put_contents(dirname((string) getenv('ADMINER_BRIDGE_TEST_CONFIG')).'/children', getmypid()."\n", FILE_APPEND);

sleep(5);

return require __DIR__.'/bootstrap.php';
