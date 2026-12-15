# Laravel Sharding

[![Packagist Version](https://img.shields.io/packagist/v/allnetru/laravel-sharding.svg)](https://packagist.org/packages/allnetru/laravel-sharding)
[![Tests](https://github.com/allnetru/laravel-sharding/actions/workflows/run-tests.yml/badge.svg?branch=main)](https://github.com/allnetru/laravel-sharding/actions/workflows/run-tests.yml)

Laravel Sharding is a toolkit for distributing data across multiple databases while keeping a familiar Eloquent workflow. The package powers production applications and provides pluggable strategies so each table can select the most appropriate sharding approach. Shards can run on MySQL, PostgreSQL, SQL Server, or SQLite as long as the connections are available to Laravel.

## Requirements

- PHP ^8.2
- Laravel 12.x or any framework using Illuminate 12 components
- MySQL, PostgreSQL, SQL Server, or SQLite for shard connections
- Redis (optional) when using the Redis-backed strategy

## Installation

Require the package via Composer:

```bash
composer require allnetru/laravel-sharding
```

The service provider is auto-discovered. Publish the configuration and optional migrations with:

```bash
php artisan vendor:publish --tag=laravel-sharding-config
php artisan vendor:publish --tag=laravel-sharding-migrations
```

Run the migrations to create metadata tables used by the built-in strategies:

```bash
php artisan migrate
```

## Configuration

1. Define shard connections through the `DB_SHARDS` environment variable. Each entry follows the format `name:host:port:database` and multiple shards are separated by semicolons.
2. When preparing to migrate or remove shards, list them in `DB_SHARD_MIGRATIONS`. New writes are skipped for shards in this list until you finish rebalancing.
3. Review `config/sharding.php` to map tables to strategies, configure shard groups, and choose ID generators. Every shard-aware model should use the provided `Shardable` trait.

A minimal example stitches these pieces together:

```dotenv
# .env
DB_SHARDS="shard-1:10.0.0.10:3306:app_shard_1;shard-2:10.0.0.11:3306:app_shard_2;shard-archive:10.0.0.12:3306:app_archive"
DB_SHARD_MIGRATIONS="shard-legacy;shard-archive"
```

```php
// config/sharding.php
return [
    'default' => 'hash',

    'strategies' => [
        'hash' => Allnetru\Sharding\Strategies\HashStrategy::class,
        'redis' => Allnetru\Sharding\Strategies\RedisStrategy::class,
        'range' => Allnetru\Sharding\Strategies\RangeStrategy::class,
        'db_range' => Allnetru\Sharding\Strategies\DbRangeStrategy::class,
        'db_hash_range' => Allnetru\Sharding\Strategies\DbHashRangeStrategy::class,
    ],

    'id_generator' => [
        'default' => 'snowflake',
        'strategies' => [
            'snowflake' => Allnetru\Sharding\IdGenerators\SnowflakeStrategy::class,
            'sequence' => Allnetru\Sharding\IdGenerators\TableSequenceStrategy::class,
        ],
        'sequence_table' => 'shard_sequences',
        // 'meta_connection' => 'pgsql', // use any connection name configured in database.php
    ],

    'connections' => [
        'shard-1' => ['weight' => 2],
        'shard-2' => ['weight' => 1],
        // 'shard-archive' => ['weight' => 1, 'replica' => true],
    ],

    'replica_count' => 1,

    'tables' => [
        // 'users' => [
        //     'strategy' => 'redis',
        //     'redis_connection' => 'shards',
        //     'redis_prefix' => 'user_shard:',
        //     'group' => 'user_data',
        // ],

        'users' => [
            'strategy' => 'db_hash_range',
            'slot_size' => 250_000,
            'connections' => [
                'shard-1' => ['weight' => 2],
                'shard-2' => ['weight' => 1],
            ],
            'meta_connection' => 'mysql',
            'group' => 'user_data',
        ],

        'profiles' => [
            // inherits the shard selected for the `users` table
            'group' => 'user_data',
            // 'id_generator' => 'sequence',
        ],

        'orders' => [
            'strategy' => 'db_range',
            'connections' => [
                'shard-1' => ['weight' => 2],
                'shard-2' => ['weight' => 1],
            ],
            'range_size' => 50_000,
            'meta_connection' => 'mysql',
            // 'range_table' => 'order_ranges',
        ],

        // 'payments' => [
        //     'strategy' => 'range',
        //     'ranges' => [
        //         ['start' => 1, 'end' => 1_000_000, 'connection' => 'shard-1'],
        //         ['start' => 1_000_001, 'end' => null, 'connection' => 'shard-2'],
        //     ],
        // ],
    ],

    'groups' => [
        'user_data' => ['users', 'profiles', 'orders'],
        // 'billing' => ['payments', 'refunds'],
    ],
];
```

Update `config/database.php` to merge the generated shard connections with your base definitions. The examples below use MySQL, but you can swap in any of Laravel's supported drivers:

```php
// config/database.php (excerpt)

use Allnetru\Sharding\Support\Config\Shards;

return [
    'default' => env('DB_CONNECTION', 'mysql'),

    'connections' => array_merge([
        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            // ... keep the rest of your base connection definition
        ],

        // other non-sharded connections...
    ], Shards::databaseConnections(env('DB_SHARDS', ''))),

    // ...
];
```

> **Note**
> Passing the `DB_SHARDS` string ensures shard definitions are available while
> configuration files are still being evaluated. In other contexts you may call
> `Shards::databaseConnections()` without arguments and it will read the
> `DB_SHARDS` environment variable directly.

A full walkthrough is available in [docs/en/sharding.md](docs/en/sharding.md).

## Usage

### Creating sharded tables

Create tables with an unsigned big integer primary key and the `is_replica` flag to track replicated rows:

```php
Schema::create('items', function (Blueprint $table) {
    $table->unsignedBigInteger('id')->primary();
    $table->boolean('is_replica')->default(false);
    $table->timestamps();
});
```

Then register the table inside `config/sharding.php`, select a strategy (`hash`, `redis`, `range`, `db_range`, or `db_hash_range`), and list the shard connections the table can use.

### ID generation

The default `snowflake` generator creates sortable 64-bit identifiers laid out
as `41 bits timestamp | 10 bits worker | 12 bits sequence`. You can switch the
global default or override per table to use a database-backed `sequence`
generator or any other configured strategy.

**Give every process that mints ids its own `worker_id`.** The sequence counter
is per process, so two processes sharing a worker id share a counter space and
can produce the same identifier. On one shard that is a primary key violation;
across shards it is a silent duplicate that later breaks `find()` and
rebalancing.

A fixed value fits one process, or a setup where something outside hands each
process its own:

```dotenv
SHARDING_WORKER_ID=1
```

Valid range is 0 to 1023. One value in the environment is read by every process
of a container — web workers, queue workers, scheduled commands — so where
there are many, **lease the worker ids instead** from any cache store with an
atomic `add()` (Redis, Memcached, the database, DynamoDB):

```dotenv
SHARDING_WORKER_LEASE_STORE=redis
SHARDING_WORKER_LEASE_TTL=600
```

Each process claims a free id on its first insert and keeps it while it lives:
the store is asked once, then once per half a lease, never per id. A process
idle past its lease claims anew before it mints, a forked child claims its own,
and the id is given back a few seconds after the process ends. Every process
minting into the same tables must lease from the same store and prefix
(`SHARDING_WORKER_LEASE_PREFIX`). A fixed `worker_id`, when set, wins.

When neither is set, or the lease store cannot be reached, the worker id is
derived from the hostname and the process id — a fallback that keeps processes
apart only by chance. An unreachable store is logged once and asked again after
`SHARDING_WORKER_LEASE_RETRY` seconds.

The epoch defaults to 2020-01-01 and 41 bits cover about 69 years from it.
Changing `SHARDING_EPOCH_MS` on a populated database reorders identifiers, so
treat it as fixed once data exists.

### Grouping related tables

Group tables so records that belong together end up on the same shard:

```php
'groups' => [
    'user_data' => ['users', 'organizations', 'billing', 'transactions'],
],
```

When models belong to a group they reuse the shard selected for the group's
primary table (for example, `users`).

Colocation needs three things together, and missing the third is the common
mistake because nothing fails loudly:

1. the entry in `groups`, with the owning table listed first;
2. `'group' => 'user_data'` in the table's own configuration;
3. `protected string $shardKey = 'user_id';` on the child model.

Without the third the child is hashed by its own primary key and lands on an
arbitrary shard, so the parent and its children end up apart while everything
appears to work.

A child whose shard key is not its primary key must not use an auto-incrementing
primary key either: two shards would hand out the same sequence values. Declare
`public $incrementing = false;` and the package generates the key for you.

### Working with data

Models using the `Shardable` trait behave like standard Eloquent models:

```php
$user = User::find(15);

$partners = Organization::where('status', OrganizationStatus::partner)
    ->paginate(50);
```

Insertions also resolve the target shard automatically. If you omit the primary key the configured ID generator assigns one before the record is saved.

### Moving what a key owns

A key decides which shard a row lives on, so changing it is not an update:
the new key may name a different database, and `update()` refuses to change a
shard key for that reason. When the move is genuinely what is wanted — a
settlement bought by the company that runs it, an account merged into another
— `ShardMover` does it:

```php
app(ShardMover::class)->move(
    new Parcel(),
    ['parcels', 'buildings', 'tasks'],
    from: $oldTenantId,
    to: $newTenantId,
    filter: fn ($query) => $query->where('settlement_id', $settlement->getKey()),
);

// a group can key its tables differently, and name their rows differently:
// give the column, or the model, per table
app(ShardMover::class)->move(new User(), [
    'user_roles' => UserRole::class,
    'user_permissions' => UserPermission::class,
], from: $userId, to: $keptUserId);
```

Within one shard it is an update. Across two it is a chunked copy followed by
a delete, in that order: a row present twice for an instant is recoverable, a
row absent from both is not. The filter narrows what moves, so a tenant can
move one settlement rather than everything it owns.

The owning table is left out of that second example on purpose: moving
`users` from one identifier to another would rewrite the row's own primary key
onto a row that already exists. What moves is what *belongs* to the key, and
the row the key names is the application's to deal with.

**It moves rows and nothing else.** Whether the move is allowed is the
application's to decide, and so is what happens if it is interrupted: there is
no transaction across connections, so a failure part-way leaves rows copied
but not yet deleted. Run it where a retry is safe — a queued job whose work is
idempotent — or take the settlement offline for the duration.

### Transactions

A transaction lives on one connection, and `DB::transaction()` opens it on the
default one — which on a sharded schema wraps nothing the callback touches:
the writes inside go to the shard their key names and commit one by one
regardless. Open it where the rows are instead:

```php
$parcel->transaction(fn () => ...);

Parcel::query()->where('tenant_id', $tenantId)->transaction(fn () => ...);
```

Both need the shard named: the row carries its key, the builder pins one with
`where(shardKey, …)` or with `onShardConnection()`. Two values of the key are
two shards and a transaction cannot span them, so that is refused with
`UnsupportedCrossShardQuery` rather than guessing which one to open.

### Running under Swoole

When the PHP process is executed inside a Swoole coroutine context (for example,
Laravel Octane with the Swoole engine), shard fan-out queries are dispatched
concurrently. The package detects the coroutine runtime automatically and uses
channels to aggregate results without blocking on each individual shard. When a
request is not already inside a coroutine, the dispatcher boots a
`Swoole\Coroutine::run()` scheduler so the queries still run in parallel. No
additional configuration is required.

#### Custom coroutine drivers

The default behaviour can be overridden from `config/sharding.php`. The
`coroutines` section accepts any class or closure that returns an implementation
of `Allnetru\Sharding\Support\Coroutine\CoroutineDriver`, allowing you to disable
coroutines entirely or integrate with an alternative runtime:

```php
'coroutines' => [
    'default' => env('SHARDING_COROUTINE_DRIVER', 'swoole'),
    'drivers' => [
        'swoole' => Allnetru\Sharding\Support\Coroutine\Drivers\SwooleCoroutineDriver::class,
        'sync' => Allnetru\Sharding\Support\Coroutine\Drivers\SyncCoroutineDriver::class,
        'amphp' => App\Sharding\AmpCoroutineDriver::class,
    ],
],
```

Point the `default` driver to `sync` (or set `SHARDING_COROUTINE_DRIVER=sync`) to
keep fan-out queries synchronous. Custom drivers may be resolved through the
Laravel container, so you can bind them as singletons or expose factory closures
for more advanced scenarios.

### Console tooling

Use the bundled Artisan commands to inspect and maintain shards:

- `php artisan shards:distribute {model} [{model} ...] [--dry-run]` – put existing rows on the shard their own key names, in chunks. One model per table: the tables of a colocation group share a key but not the column it lives in (`users.id` and `user_roles.user_id` are the same key under two names), and only the model knows its own. `--dry-run` counts what is misplaced without moving anything, which is what to run before an upgrade.
- `php artisan shards:rebalance {model} [{model} ...]` – move the rows of a colocation group between shards with optional `--from`, `--to`, `--start`, and `--end` filters. Model classes rather than table names, one per table of the group, for the same two reasons `shards:distribute` takes them: a table name cannot find the model outside `App\Models`, and only the model knows the column its own shard key lives in. Every populated table of the group has to be named — the routing being handed over belongs to the group, so moving one table would strand the others behind it — and an empty sibling may be left out. `--start` and `--end` bound the **shard key**; a range strategy needs both of them with `--to`, and `db_hash_range` refuses either of them with `--to`, because its slots are hashes of the key rather than ranges of it and a partly moved slot cannot be redirected.
- `php artisan shards:migrate` – run shard-specific migrations across every configured connection.

## Testing

Clone the repository and install dependencies before running the test suite:

```bash
composer install
composer test
```

## Contributing

Please review the [CONTRIBUTING.md](CONTRIBUTING.md) guide for details about our workflow, coding standards, and security policy.

## Security

If you discover a security vulnerability, please follow the disclosure process described in [CONTRIBUTING.md](CONTRIBUTING.md#security-vulnerabilities).

## License

Laravel Sharding is open-sourced software licensed under the [MIT license](LICENSE.md).
