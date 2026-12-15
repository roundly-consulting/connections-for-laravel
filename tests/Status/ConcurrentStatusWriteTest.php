<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use RoundlyConsulting\Connections\Actions\AcceptConnection;
use RoundlyConsulting\Connections\Actions\BlockConnection;
use RoundlyConsulting\Connections\Actions\DisconnectConnection;
use RoundlyConsulting\Connections\Facades\Connections;
use RoundlyConsulting\Connections\Tests\Team;
use RoundlyConsulting\Connections\Tests\User;

/*
 * 2026-12-15 chat review (Rust twin): accept, block and disconnect read the pair, then wrote it
 * outside a transaction, so two concurrent calls both saw the old status and both dispatched
 * their event. The read that decides must be the locking one, in the write's transaction.
 */
dataset('status writes', [
    'accept' => [AcceptConnection::class],
    'block' => [BlockConnection::class],
    'disconnect' => [DisconnectConnection::class],
]);

test('the deciding read is a locking read in the write transaction', function (string $action): void {
    $user = User::create();
    $team = Team::create();
    Connections::between($user, $team)->invite();

    $baseline = DB::connection()->transactionLevel();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [strtolower($query->sql), $query->connection->transactionLevel()];
    });

    app($action)->execute($user, $team);

    $update = collect($queries)->first(fn (array $query): bool => str_starts_with($query[0], 'update'));
    $reads = collect($queries)->filter(fn (array $query): bool => str_starts_with($query[0], 'select'));

    expect($update)->not->toBeNull()
        ->and($update[1])->toBeGreaterThan($baseline)
        ->and($reads->every(fn (array $query): bool => $query[1] > $baseline))->toBeTrue();
})->with('status writes');
