<?php

declare(strict_types=1);

use AdminerBridge\AdminerBridge\AdminerBridge;

afterEach(function (): void {
    unset($_SERVER['LARAVEL_OCTANE']);
    putenv('LARAVEL_OCTANE');
});

it('runs Adminer inline by default outside Octane', function (): void {
    expect(app(AdminerBridge::class)->runsInProcess())->toBeFalse();
});

it('runs Adminer in a process by default under Octane', function (string $signal): void {
    $signal === 'environment' ? putenv('LARAVEL_OCTANE=1') : $_SERVER['LARAVEL_OCTANE'] = '1';

    expect(app(AdminerBridge::class)->runsInProcess())->toBeTrue();
})->with(['environment', 'server variable']);

it('follows an explicit mode regardless of the runtime', function (string $mode, bool $octane, bool $inProcess): void {
    config(['adminer-bridge.isolation.mode' => $mode]);

    if ($octane) {
        putenv('LARAVEL_OCTANE=1');
    }

    expect(app(AdminerBridge::class)->runsInProcess())->toBe($inProcess);
})->with([
    'inline under Octane' => ['inline', true, false],
    'process outside Octane' => ['process', false, true],
]);

it('rejects an unknown mode', function (): void {
    config(['adminer-bridge.isolation.mode' => 'thread']);

    app(AdminerBridge::class)->runsInProcess();
})->throws(InvalidArgumentException::class);
