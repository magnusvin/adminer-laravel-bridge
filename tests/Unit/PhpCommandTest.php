<?php

declare(strict_types=1);

use AdminerBridge\AdminerBridge\AdminerProcess;

/**
 * The PHP that process mode starts the child with, for runtimes other than
 * the one running the tests: the binaries are files in a temporary directory,
 * executable or not, standing in for PHP_BINARY, PHP_BINDIR/php, and
 * /proc/self/exe.
 */
beforeEach(function (): void {
    // Windows decides is_executable() by the file extension, not the mode.
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Process mode is not supported on Windows.');
    }

    $this->directory = sys_get_temp_dir().'/adminer-bridge-php-'.bin2hex(random_bytes(8));
    mkdir($this->directory.'/bin', 0700, true);

    $this->executable = function (string $name, bool $executable = true): string {
        $path = $this->directory.'/'.$name;
        touch($path);
        chmod($path, $executable ? 0700 : 0600);

        return $path;
    };
});

afterEach(function (): void {
    if (! isset($this->directory)) {
        return;
    }

    foreach (['bin/php', 'cli', 'frankenphp'] as $name) {
        @unlink($this->directory.'/'.$name);
    }

    rmdir($this->directory.'/bin');
    rmdir($this->directory);
});

it('runs the CLI binary itself under the CLI', function (): void {
    $cli = ($this->executable)('cli');
    ($this->executable)('bin/php');

    expect(AdminerProcess::phpCommandFor(null, 'cli', $cli, $this->directory.'/bin'))->toBe([$cli]);
});

it('runs the php next to the running PHP when there is one', function (string $sapi): void {
    $php = ($this->executable)('bin/php');
    $self = ($this->executable)('frankenphp');

    expect(AdminerProcess::phpCommandFor(null, $sapi, '', $this->directory.'/bin', $self))->toBe([$php]);
})->with(['FrankenPHP from the official images' => ['frankenphp'], 'PHP-FPM' => ['fpm-fcgi']]);

it('runs a static FrankenPHP binary\'s own php-cli when no php is next to it', function (bool $phpPresent): void {
    ($this->executable)('bin/php', executable: false);

    if (! $phpPresent) {
        unlink($this->directory.'/bin/php');
    }

    $self = ($this->executable)('frankenphp');

    expect(AdminerProcess::phpCommandFor(null, 'frankenphp', '', $this->directory.'/bin', $self))->toBe([$self, 'php-cli']);
})->with(['no php' => [false], 'a php that is not executable' => [true]]);

it('fails with a clear message when FrankenPHP has neither a php nor an executable of its own', function (): void {
    // As on macOS, which has no /proc/self/exe.
    AdminerProcess::phpCommandFor(null, 'frankenphp', '', $this->directory.'/bin', $this->directory.'/missing');
})->throws(RuntimeException::class, 'is not executable, and neither is');

it('never runs php-cli outside FrankenPHP', function (): void {
    $self = ($this->executable)('frankenphp');

    AdminerProcess::phpCommandFor(null, 'fpm-fcgi', '', $this->directory.'/bin', $self);
})->throws(RuntimeException::class, 'set adminer-bridge.isolation.php');

it('runs the configured command whatever the runtime', function (mixed $configured, array $command): void {
    ($this->executable)('bin/php');
    $self = ($this->executable)('frankenphp');

    expect(AdminerProcess::phpCommandFor($configured, 'frankenphp', '', $this->directory.'/bin', $self))->toBe($command);
})->with([
    'a path' => ['/opt/php/bin/php', ['/opt/php/bin/php']],
    'a command with arguments' => [['/opt/frankenphp', 'php-cli'], ['/opt/frankenphp', 'php-cli']],
]);
