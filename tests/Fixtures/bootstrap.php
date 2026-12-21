<?php

declare(strict_types=1);

use AdminerBridge\AdminerBridge\AdminerBridgeServiceProvider;
use Orchestra\Testbench\Foundation\Application;

/**
 * The application an Adminer child process boots in this package's tests:
 * Testbench with the package provider, plus the config the test wrote to the
 * file named by ADMINER_BRIDGE_TEST_CONFIG. A child inherits the test's
 * environment, not its in-memory config.
 */
$app = Application::create(options: ['extra' => ['providers' => [AdminerBridgeServiceProvider::class]]]);

$file = getenv('ADMINER_BRIDGE_TEST_CONFIG');

if (is_string($file) && is_file($file)) {
    foreach ((array) json_decode((string) file_get_contents($file), true) as $key => $value) {
        $app['config']->set($key, $value);
    }
}

return $app;
