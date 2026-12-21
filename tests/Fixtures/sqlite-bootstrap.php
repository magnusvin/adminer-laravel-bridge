<?php

declare(strict_types=1);

use AdminerBridge\AdminerBridge\AdminerBridgeAdminer;

/**
 * bootstrap.php with an Adminer that lets a SQLite database in with any
 * password - the job Adminer's own Password plugin does in a real install -
 * so the tests can log in without a database server. Defining
 * adminer_object() first makes the bridge's adminer-object.php leave it be.
 */
function adminer_object(): AdminerBridgeAdminer
{
    return new class(true, false, false, null, null, null, '#b91c1c', 'top', null) extends AdminerBridgeAdminer
    {
        public function login(string $login, #[SensitiveParameter] string $password): bool
        {
            return true;
        }
    };
}

return require __DIR__.'/bootstrap.php';
