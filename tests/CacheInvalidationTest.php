<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Connections\Cache;
use RoundlyConsulting\Connections\Events\ConnectionPermissionsChanged;
use RoundlyConsulting\Connections\Facades\Connections;
use RoundlyConsulting\Connections\Tests\Team;
use RoundlyConsulting\Connections\Tests\User;

beforeEach(function (): void {
    Cache::flush();
});

test('a grant is visible without forcing a fresh lookup', function (): void {
    $user = User::create();
    $team = Team::create();

    Connections::between($user, $team)->connect();

    // Prime the cache with a miss.
    expect($user->hasPermissionThroughConnection($team, 'view'))->toBeFalse();

    Connections::between($user, $team)->permissions()->grant('view');

    expect($user->hasPermissionThroughConnection($team, 'view'))->toBeTrue();
});

test('a disconnect is visible without forcing a fresh lookup', function (): void {
    $user = User::create();
    $team = Team::create();

    Connections::between($user, $team)->withPermissions('view')->connect();

    expect($user->hasPermissionThroughConnection($team, 'view'))->toBeTrue();

    Connections::between($user, $team)->disconnect();

    expect($user->hasPermissionThroughConnection($team, 'view'))->toBeFalse();
});

test('with cache disabled every check re-queries', function (): void {
    config()->set('connections.cache.enabled', false);

    $user = User::create();
    $team = Team::create();

    Connections::between($user, $team)->withPermissions('view')->connect();

    expect(Cache::enabled())->toBeFalse()
        ->and($user->hasPermissionThroughConnection($team, 'view'))->toBeTrue();

    // No key should have been stored when the cache is disabled.
    expect(Cache::has($user->connectionCacheKey($team)))->toBeFalse();
});

// 2026-12-15 chat review (Rust twin): the cache was forgotten only after the transaction, so a
// ConnectionPermissionsChanged listener read the request's cached answer from before the change.
test('a permissions listener sees the change, not the cached answer', function (): void {
    $user = User::create();
    $team = Team::create();
    $seen = [];

    Event::listen(
        ConnectionPermissionsChanged::class,
        function () use ($user, $team, &$seen): void {
            $seen[] = $user->hasPermissionThroughConnection($team, 'view');
        },
    );

    Connections::between($user, $team)->connect();
    expect($user->hasPermissionThroughConnection($team, 'view'))->toBeFalse();

    Connections::between($user, $team)->permissions()->grant('view');
    Connections::between($user, $team)->permissions()->revoke('view');
    Connections::between($user, $team)->permissions()->sync('view');
    Connections::between($user, $team)->permissions()->clear();

    expect($seen)->toBe([true, false, true, false]);
});
