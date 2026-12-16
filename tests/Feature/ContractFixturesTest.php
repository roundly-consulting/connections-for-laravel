<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Connections\Enums\ConnectionStatus;
use RoundlyConsulting\Connections\Exceptions\ConnectionNotFound;
use RoundlyConsulting\Connections\Exceptions\InvalidStatusTransition;
use RoundlyConsulting\Connections\Exceptions\MissingConnectable;
use RoundlyConsulting\Connections\Facades\Connections;
use RoundlyConsulting\Connections\Models\Connection;
use RoundlyConsulting\Connections\Tests\Team;
use RoundlyConsulting\Connections\Tests\User;

/*
 * The contract fixtures the Rust twin (connections-for-rust-laravel) copies byte-identical: the
 * package table's SQLite schema and the stored shapes and rules of a fixed scenario (wildcard
 * matching, the permission scope, status transitions, stored rows, the cache key, error
 * messages). Run with CONNECTIONS_WRITE_CONTRACT=1 to rewrite them.
 */

function connectionsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('CONNECTIONS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/**
 * Compares a fixture by content with object keys sorted: PostgreSQL and MySQL store a JSON
 * column with their own key order, so only SQLite reproduces the fixture byte for byte.
 */
function connectionsContractUnordered(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    expect(connectionsSortKeys(json_decode($actual, true, flags: JSON_THROW_ON_ERROR)))
        ->toBe(connectionsSortKeys(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)), "contract fixture [{$name}]");
}

function connectionsSortKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(connectionsSortKeys(...), $value);

    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return $value;
}

/** @param array<mixed> $value */
function connectionsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

function connectionsContractTime(?CarbonInterface $instant): ?string
{
    return $instant?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $indexes = array_map(static fn (array $index): array => [
        'name' => $index['name'],
        'columns' => $index['columns'],
        'unique' => (bool) $index['unique'],
        'primary' => (bool) $index['primary'],
    ], Schema::getIndexes('connections'));
    usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

    $foreignKeys = array_map(static fn (array $key): array => [
        'columns' => $key['columns'],
        'foreign_table' => $key['foreign_table'],
        'foreign_columns' => $key['foreign_columns'],
        'on_update' => strtolower((string) $key['on_update']),
        'on_delete' => strtolower((string) $key['on_delete']),
    ], Schema::getForeignKeys('connections'));

    connectionsContract('schema.sqlite.json', connectionsContractJson([
        'connections' => [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns('connections')),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ],
    ]));
});

it('matches the wire contract fixture', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-02 08:00:00', 'UTC'));
    Relation::morphMap(['user' => User::class, 'team' => Team::class]);

    try {
        $matching = [];

        foreach ([
            ['*', 'posts.edit'],
            ['*', "line\nbreak"],
            ['posts.*', 'posts.edit'],
            ['posts.*', 'posts'],
            ['posts.*', 'posts.comments.delete'],
            ['posts.*.edit', 'posts.1.edit'],
            ['posts.*.edit', 'posts.edit'],
            ['*.edit', 'posts.edit'],
            ['posts.edit', 'posts.edit'],
            ['Posts.edit', 'posts.edit'],
            ['posts.edit', 'posts.edit.all'],
            ['a.b', 'axb'],
            ['a+b', 'a+b'],
            ['post?', 'posts'],
            ['[a]', '[a]'],
            ['posts.*', "posts.\nedit"],
            ['é*', 'élan'],
            ['', ''],
            ['', 'posts'],
        ] as [$granted, $ability]) {
            $matching[] = [
                'granted' => $granted,
                'ability' => $ability,
                'matches' => (new Connection(['permissions' => [$granted]]))->hasPermission($ability),
            ];
        }

        $transitions = [];

        foreach (ConnectionStatus::cases() as $from) {
            foreach (ConnectionStatus::cases() as $to) {
                $transitions[$from->value][$to->value] = $from->canTransitionTo($to);
            }
        }

        $ada = User::query()->create();
        $bob = User::query()->create();
        $scoped = User::query()->create();
        $teams = [];

        for ($index = 0; $index < 4; $index++) {
            $teams[] = Team::query()->create();
        }

        Connections::between($ada, $teams[0])
            ->withPermissions('posts.edit', 'posts.*', 'posts.edit')
            ->withMeta(['role' => 'editor', 'nested' => ['level' => 2, 'tags' => ['a', 'b']]])
            ->expiringAt(Carbon::now()->addDays(10))
            ->connect();
        $ada->inviteConnection($teams[1]);
        $ada->grantThroughConnection($teams[0], 'comments.delete', 'posts.edit');
        $ada->revokeThroughConnection($teams[0], 'posts.*');
        Connections::between($ada, $teams[2])->connect();
        Connections::between($ada, $teams[2])->block();
        Connections::between($ada, $teams[2])->disconnect();
        Connections::between($ada, $teams[2])->withPermissions('ignored.after.block')->connect();
        Connections::between($bob, $teams[0])->withPermissions('*')->withMeta(['since' => 'now'])->connect();
        Connections::between($bob, $teams[0])->withMeta(['extra' => true])->connect();
        Connections::between($bob, $teams[1])->withPermissions('x')->connect();
        Connections::between($bob, $teams[1])->disconnect();
        Connections::between($bob, $teams[3])->withPermissions('y')->connect();
        Connections::between($bob, $teams[3])->disconnect();
        Connections::between($bob, $teams[3])->reconnect();
        Connections::between($bob, $teams[3])->extend(Carbon::now()->addHours(5));

        $rows = Connection::query()->withTrashed()->orderBy('id')->get()->map(static fn (Connection $row): array => [
            'id' => $row->id,
            'connector_type' => $row->connector_type,
            'connector_id' => $row->connector_id,
            'connectable_type' => $row->connectable_type,
            'connectable_id' => $row->connectable_id,
            'permissions' => array_values($row->permissions->all()),
            'status' => $row->status->value,
            'meta' => $row->meta,
            'expires_at' => connectionsContractTime($row->expires_at),
            'created_at' => connectionsContractTime($row->created_at),
            'updated_at' => connectionsContractTime($row->updated_at),
            'deleted_at' => connectionsContractTime($row->deleted_at),
        ])->all();

        $sets = [['posts.comments.delete'], ['posts.*'], ['posts.comments.*'], ['*'], ['posts.*.delete'], ['comments.*'], []];
        $targets = [];

        foreach ($sets as $set) {
            $team = Team::query()->create();
            $targets[$team->id] = $set;
            Connections::between($scoped, $team)->withPermissions(...$set)->connect();
        }

        $scope = [];

        foreach (['posts.comments.delete', 'posts.edit', 'comments.x', 'posts', '*'] as $permission) {
            $ids = $scoped->connections()->withPermission($permission)->pluck('connectable_id')
                ->map(static fn (mixed $id): int => (int) $id)->sort()->values()->all();
            $scope[] = [
                'permission' => $permission,
                'grants' => array_map(static fn (int $id): array => $targets[$id], $ids),
            ];
        }

        $errors = [
            'not_found' => ConnectionNotFound::between($ada, new Team(['id' => 99]))->getMessage(),
            'transition' => InvalidStatusTransition::from(ConnectionStatus::Accepted, ConnectionStatus::Pending)->getMessage(),
            'blocked' => InvalidStatusTransition::blocked(ConnectionStatus::Accepted)->getMessage(),
            'missing_connectable' => MissingConnectable::make()->getMessage(),
            'missing_connectables' => MissingConnectable::collection()->getMessage(),
        ];

        $compare = DB::connection()->getDriverName() === 'sqlite' ? connectionsContract(...) : connectionsContractUnordered(...);

        $compare('wire.json', connectionsContractJson([
            'matching' => $matching,
            'transitions' => $transitions,
            'rows' => $rows,
            'with_permission' => $scope,
            'cache_key' => $ada->connectionCacheKey($teams[0]),
            'errors' => $errors,
        ]));
    } finally {
        Relation::morphMap([], false);
        Carbon::setTestNow();
    }
});
