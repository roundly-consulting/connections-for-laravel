# Changelog

All notable changes to `connections-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.1.1 - 2026-12-16

### Fixed

- A `ConnectionPermissionsChanged` listener reads the new permission set: the request cache is
  forgotten before the event, not only after the transaction.
- The fake records bulk verbs per target written: `disconnectAll()` / `revokeAll()` skip pairs
  without a live connection, and a failing `grantAll()` / `revokeAll()` keeps the records of the
  targets before it.
- Accept, block and disconnect read the pair under its row lock and write in one transaction: of
  two concurrent calls on one pair only the first writes and dispatches its event.

## 2.1.0 - 2026-11-09

### Added

- `gate_mode` config (`CONNECTIONS_GATE_MODE`): `after` registers the Gate integration as a
  `Gate::after` hook, so it answers only when no policy, ability definition or other before hook
  did and can never override a deny. `before` (today's `Gate::before` hook, where a connection
  grant beats a denying policy) stays the default.
- `gate_wildcards` config (`CONNECTIONS_GATE_WILDCARDS`, on by default): set it off so only a
  grant naming the exact ability answers through the Gate. A stored `*` or `posts.*` then no
  longer allows every ability; `hasPermissionThroughConnection()` and the other direct checks
  still honour wildcards.
- `php artisan about` reports the gate mode and whether gate wildcards are on.

### Security

- With the Gate integration on, a connection holding `*` allowed every ability on the
  connectable, `delete` included, over a policy that denied it. Set `connections.gate_mode` to
  `after` (and `connections.gate_wildcards` to `false` if wildcards should never reach the Gate).

### Planned for the next major

- `connections.gate_mode` defaults to `after`: the Gate integration never overrides a policy's
  deny. Hosts that rely on a connection grant beating a policy set `gate_mode` to `before`.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.1.2 - 2026-10-17

### Fixed

- Factories build the configured model when a host swaps it.

## 1.1.1 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, enums `^1.1.0`;
  dev: testing `^1.2.1`.

## 1.1.0 - 2026-10-05

### Added

- `ConnectionData` (its constructor and `fromModels()`) takes an optional `mergePermissions` flag,
  `false` by default: a write that lands on the pair's live row adds its permissions to the stored
  set instead of replacing it.
- `BulkConnect::execute()` takes an optional trailing `replaceMeta` flag, `false` by default, so a
  direct call can overwrite the stored meta the way `connectAll()` after `replaceMeta()` does.
- `PendingConnection::storedConnection()` is now `protected`, so a `PendingConnection` subclass can
  read the pair's stored connection.

### Changed

- Maintenance: CI also runs the test suite against MySQL 8, alongside SQLite and Postgres.
- Maintenance: `composer.json` `homepage` and `support.docs` link to the package documentation.
- Documentation: the README hero image uses an absolute URL, so it renders on Packagist and other
  sites.

### Fixed

- `isConnectedToAny()` and `hasConnectorFromAny()` now resolve a class name through the morph
  map, so they find links stored under an alias.
- `connectAll()` honours `replaceMeta()` instead of merging the staged meta into the stored meta.
- Laravel's `model:prune` no longer force-deletes expired blocked connections, so a block
  survives pruning and the pair cannot connect afresh afterwards.
- `Connections::fake()` records `asPending()->connect()`, `asPending()->connectAll()` and a
  plain connect that creates an invitation under `default_status=pending` as `invite`, so
  `assertInvited()` passes and `assertNothingInvited()` fails for them.
- `sync()` writes a model listed twice only once (its last target wins), so `SyncResult` no
  longer reports the same id as both attached and updated.
- `connectAll()`, `disconnectAll()` and `sync()` open their transaction on the connection
  model's database rather than the app default, so a failure rolls the whole batch back when
  `connections.model` lives on another connection.
- Connection events (`ConnectionCreated`, `ConnectionUpdated`, `ConnectionRemoved`,
  `ConnectionRestored`, `ConnectionInvited`, `ConnectionAccepted`, `ConnectionBlocked`,
  `ConnectionPermissionsChanged`) now implement `ShouldDispatchAfterCommit`: inside a transaction
  they fire once it commits and never for a write that is rolled back (a failed `connectAll()` /
  `sync()`, or a host transaction).
- Two concurrent first connects of the same pair on MySQL no longer deadlock (1213): the create
  path locks the pair's row only once it exists, so the losing insert is applied to the winning
  row as documented.
- Permission writes (`grant()`, `revoke()`, `sync()`, `clear()` and their trait/bulk forms) read
  and write the row in one transaction on the connection model's database with the row locked,
  so a concurrent revoke can no longer be undone by a grant, and a grant that loses the create
  race adds to the winner's permissions instead of overwriting them.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- Many-to-many connections between any Eloquent models via the `HasConnections` trait and the
  `Connectable` contract, with per-connection permissions and optional expiry.
- A fluent `Connections` facade —
  `Connections::between($user, $team)->withPermissions(...)->connect()` — plus trait verbs such as
  `connectTo()`, `grantThroughConnection()` and `disconnectFrom()`.
- A `permissions()` sub-accessor on every pair —
  `Connections::between($a, $b)->permissions()->grant()/revoke()/sync()/clear()/all()/has()/hasAny()/hasAll()` —
  with wildcard matching (`*`, `posts.*`); access requires an active connection by default.
- `Connections::between($a, $b)->find()` (the pair's connection in any status),
  `Connections::from($user)->sync([...])` (reconcile to an exact set),
  `Connections::expiring($days)` (every connection expiring soon) and `Connections::flushCache()`.
- Invitation flows: `invite()` creates a pending connection that the other side accepts or
  blocks (`acceptConnectionFrom()`, `blockConnectionFrom()`), tracked by `ConnectionStatus`.
- Free-form JSON metadata on each connection (`withMeta()`, `meta('dot.key')`).
- Bulk operations: `toMany()` with `connectAll()` / `grantAll()` / `revokeAll()`, and
  `syncConnections()` returning a typed `SyncResult`.
- `toggle()`, `reconnect()` and `restore()` for soft-deleted connections, plus query scopes and
  typed fetches (`activeConnections()`, `expiringConnections()`, `connectionsWithPermission()`).
- Lifecycle actions and events (`ConnectionCreated`, `ConnectionInvited`, `ConnectionAccepted`,
  `ConnectionPermissionsChanged`, `ConnectionExpiring`, …) for every write.
- An opt-in `Gate::before` integration (`connections.register_gate`) so
  `$user->can('publish', $team)` authorizes through connections.
- Artisan commands: `connections:prune`, `connections:notify-expiring` and the
  `make:connectable` model generator.
- `Connections::fake()` — a recording fake that also captures injected-manager, sub-accessor and
  `HasConnections` trait calls, with an `assert*` / `assertNothing*` pair for every write
  (`assertConnected()`, `assertDisconnected()`, `assertGranted()`, `assertRevoked()`,
  `assertPermissionsSynced()`, `assertSynced()`, `assertExtended()`, `assertReconnected()`,
  `assertPruned()`, …).

### Changed

- The `Connections` facade resolves `ConnectionManager::class`; the `'connections'` container
  alias is gone — inject or `app(ConnectionManager::class)`.
- Pair permission verbs moved under `permissions()`: `between()->grant/revoke/sync/clearPermissions/can`
  became `between()->permissions()->grant/revoke/sync/clear/has`. `between()->sync()` now means
  "reconcile connections" (the old `syncConnections()` use case); the staged-permission fallback of
  the old `grant()` is gone — pass the permissions.
- `syncConnections()` / `from()->sync()` take `Connectable` or `SyncTarget` items only; the
  `['model' => …, 'permissions' => …]` array form is removed (pass a `SyncTarget`).
- `HasConnections` writes delegate to `ConnectionManager` instead of calling actions, so the fake
  and host overrides see them. `Cache` is `@internal` — use `Connections::flushCache()`.

### Fixed

- Re-connecting (`connect()`, `invite()`, `toggle()`, `connectAll()`, `sync()`) keeps an existing
  connection's status, permissions and expiry unless restated, and never lifts a block — only
  `accept()` does. Every status change goes through `ConnectionStatus::canTransitionTo()`; an
  invalid one throws `InvalidStatusTransition`.
- Re-connecting, granting, inviting, toggling or syncing a pair after a disconnect or prune no
  longer hits the unique index: the soft-deleted row is revived (a blocked one stays blocked).
- `revokeAll()` reaches pending, blocked and expired connections.
- `permissions()->clear()` (now the `ClearPermissions` action) throws `ConnectionNotFound` instead
  of creating a connection.
- The in-request permission cache is container-scoped, so it resets per request / queued job
  (Octane included), and `prune()` flushes it.
- `connectablesOfType()` / `connectorsOfType()` and `connectionsWithPermission()` count only
  active connections while `enforce_active_on_check` is on; the `withPermission` scope honours
  `*` and trailing segment wildcards.
- Boolean config flags accept env strings (`on`/`off`, `yes`/`no`, `1`/`0`) and
  `CONNECTIONS_EXPIRY_DEFAULT` accepts a numeric string of seconds.
