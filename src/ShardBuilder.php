<?php

namespace Allnetru\Sharding;

use Allnetru\Sharding\Exceptions\UnsupportedCrossShardQuery;
use Allnetru\Sharding\ShardingManager;
use Allnetru\Sharding\Support\Colocation;
use Allnetru\Sharding\Support\Coroutine\CoroutineDispatcher;
use ArrayIterator;
use Closure;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Iterator;
use Throwable;

/**
 * Eloquent builder that queries across multiple shard connections.
 *
 * Parameterised by the model, so a query keeps its type: unparameterised, a
 * `Model::query()` was inferred as the base builder and the methods this one
 * adds read as undefined.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends EloquentBuilder<TModel>
 *
 * @method ShardBuilder<TModel> withoutReplicas()
 */
class ShardBuilder extends EloquentBuilder
{
    /** The global scope a shardable model keeps replica rows out of every read with. */
    public const WITHOUT_REPLICAS_SCOPE = 'without_replicas';

    /**
     * Whether the shard a call's subquery may stand on is being read: a scope applied meanwhile forwards as before.
     *
     * @var bool
     */
    protected bool $readingSubqueryShard = false;

    /**
     * The query this builder writes a nested condition of: the one that names the key.
     *
     * @var self<TModel>|null
     */
    protected ?self $nestedIn = null;

    /**
     * Indicates whether the builder operates on a single shard connection.
     */
    protected bool $singleConnection = false;

    /**
     * How many values of an `IN` are still worth resolving one by one.
     *
     * Above this the resolution costs more than the fan-out it saves, and a
     * list that long is usually about to cover every shard anyway.
     */
    protected const MAX_PINNED_KEYS = 100;

    /**
     * The connections this query has to be run on.
     *
     * @return array<string, array{weight:int}>
     */
    protected function connections(): array
    {
        $all = app(ShardingManager::class)->connectionsFor($this->getModel());

        return $this->connectionsFromShardKey($all) ?? $all;
    }

    /**
     * The connections a query's own shard key restricts it to.
     *
     * Until this existed nothing looked at a query at all: a read that named
     * its shard key exactly — `where('tenant_id', 5)` — still opened a cursor
     * on every shard and merged the results. Correct, and N times the work,
     * which made «a query has to know its key» a rule that bought nothing but
     * the shape of the schema. Only `onShardConnection()` and the relation
     * resolver ever narrowed anything.
     *
     * The soundness argument is one sentence: with no `or` at the top
     * level the predicate is a conjunction, and a conjunction that contains
     * `key = value` can only match rows whose key is that value — which live
     * on the connections the strategy names for it. Every other clause ANDed
     * beside it can narrow the result further but can never add a row from
     * another shard, so it does not have to be understood at all.
     *
     * That is why anything unrecognised is left alone rather than reasoned
     * about. Pinning a query that should have fanned out does not produce a
     * slow answer, it produces a silently incomplete one, and a missing
     * row is the one failure this package must not have. So the rule is: bind
     * on a clause we are certain about, or do not bind.
     *
     * @param array<string, array{weight:int}> $all Every connection of the model.
     *
     * @return array<string, array{weight:int}>|null Null when the query names no key.
     */
    protected function connectionsFromShardKey(array $all): ?array
    {
        if ($this->singleConnection || $all === []) {
            return null;
        }

        /*
        | The switch exists for one window and it is a real one: while
        | `shards:rebalance` is moving rows, a row can sit on one connection
        | while its slot already names another. A fan-out finds it either way;
        | a pinned read asks the connection the slot names and misses it.
        */
        if (!(bool) config('sharding.pin_by_key', true)) {
            return null;
        }

        $model = $this->getModel();

        if (!method_exists($model, 'getShardKey')) {
            return null;
        }

        $values = $this->shardKeyValues($model->getShardKey(), $model->getTable());

        if ($values === null || $values === []) {
            return null;
        }

        $manager = app(ShardingManager::class);
        $names = [];

        foreach ($values as $value) {
            $resolved = $manager->connectionFor($model, $value);

            /*
            | The primary only, and that is the difference between an
            | optimisation and a gesture. `connectionFor()` answers with the
            | primary followed by its replicas, and a replica cannot answer
            | any read at all: `replicateForConnection()` puts an
            | unconditional `is_replica = false` on every per-shard copy, so a
            | query sent there is guaranteed to come back empty. Scheduling one
            | costs a round trip for a certainty — and with the package's
            | default of one replica, a keyed read would still touch two
            | connections, which in a two-shard deployment is every shard there
            | is, so the one-shard read would not have been one.
            |
            | Removing the `without_replicas` scope does not change that: the
            | predicate the copy adds is a `where`, not the scope, and it is
            | applied before the removals are copied over. Reading the copies
            | is a feature this package does not have; pinning to the primary
            | therefore loses nothing.
            */
            $names[(string) ($resolved[0] ?? '')] = true;
        }

        unset($names['']);

        $pinned = array_intersect_key($all, $names);

        /*
        | An empty intersection means the strategy named a connection this
        | model is not configured for — a stale slot, a connection removed
        | from the list. Falling back to the fan-out answers the question
        | correctly and slowly; trusting the intersection would answer it
        | quickly and wrongly, with no rows and no error.
        */
        return $pinned === [] ? null : $pinned;
    }

    /**
     * The shard key values a conjunction of `where`s binds the query to.
     *
     * @param string $shardKey The model's shard key column.
     * @param string $table The model's table, for a qualified column.
     *
     * @return list<mixed>|null Null when nothing binds it.
     */
    protected function shardKeyValues(string $shardKey, string $table): ?array
    {
        /*
        | The predicate with the model's global scopes applied, and not the raw
        | one. `ShardBuilder::get()` does not apply them at the top — it copies
        | them onto each per-shard copy, which applies them itself — so the raw
        | `wheres` are not what will run. A scope that adds a top-level
        | alternative would then be invisible here and the query would be
        | pinned on a predicate narrower than the one executed, losing the rows
        | the scope was there to admit. `applyScopes()` answers on a clone, so
        | nothing here changes the builder.
        */
        $query = $this->applyScopes()->getQuery();

        /*
        | A union is a second predicate the loop below never sees:
        | `where('id', 1)->union(where('id', 2))` would pin to the first key's
        | shard and run the union arm there, and the second row would simply
        | not be found. Routing a union properly means agreeing on the shards
        | of every arm, which is a different feature; until then it fans out.
        */
        if (($query->unions ?? []) !== []) {
            return null;
        }

        $wheres = $this->conjunctiveWheres($query->wheres);

        if ($wheres === null || $wheres === []) {
            return null;
        }

        foreach ($wheres as $where) {
            $type = $where['type'] ?? '';
            $column = $where['column'] ?? null;

            if (!is_string($column) || !$this->isShardKeyColumn($column, $shardKey, $table)) {
                continue;
            }

            // an equality binds the query to exactly one shard, which is the
            // case worth having: it is what almost every read of the product
            // looks like
            if ($type === 'Basic' && ($where['operator'] ?? '') === '=') {
                $value = $where['value'] ?? null;

                if ($this->isPinnableValue($value)) {
                    return [$value];
                }

                continue;
            }

            if ($type === 'In') {
                $candidates = $where['values'] ?? [];

                if (!is_array($candidates)
                    || $candidates === []
                    || count($candidates) > static::MAX_PINNED_KEYS) {
                    continue;
                }

                foreach ($candidates as $candidate) {
                    if (!$this->isPinnableValue($candidate)) {
                        continue 2;
                    }
                }

                return array_values($candidates);
            }
        }

        return null;
    }

    /**
     * The leaf clauses of a predicate that is a conjunction all the way down.
     *
     * Two words disqualify the whole predicate, and both for the same reason:
     * it stops being a conjunction of things that must all hold.
     *
     * `or` is the obvious one — `where('tenant_id', 5)->orWhere('tenant_id',
     * 6)` matches rows on two shards, and an `or` whose other side names no
     * key at all matches rows anywhere.
     *
     * `not` is the one that looks safe and is not. Laravel writes
     * `whereNot('id', 1)` as an ordinary `Basic` equality with the boolean
     * «and not», so a reader would take it as `id = 1` and pin the query to
     * that key's shard — while the predicate it actually runs matches every
     * other identifier, all of which live elsewhere. That is the exact
     * failure this guard exists to prevent, arriving through the clause that
     * reads most like the one it is safe to trust.
     *
     * A nested group joined by `and` is opened up. `where(['tenant_id' => 5,
     * 'name' => 'x'])` — the shape `firstOrCreate()` and every array `where`
     * produce — compiles to one `Nested` clause wrapping the pair, and reading
     * only the top level saw no key in it at all: the read fanned out over a
     * predicate that named its shard exactly. A conjunction inside a
     * conjunction is still a conjunction, so its leaves count the same as the
     * outer ones.
     *
     * A group that is not a plain conjunction inside — `(a or b)` — is not
     * opened, and does not disqualify anything either. `k = 5 and (a or b)`
     * still matches only rows whose key is 5: the group is one more clause
     * ANDed beside the key, and like every such clause it can narrow the
     * result but never add a row from another shard. What it cannot do is
     * offer a leaf of its own, so a key named only inside it is not seen and
     * the read fans out, which is the safe direction.
     *
     * @param array<int, array<string, mixed>> $wheres
     * @return list<array<string, mixed>>|null Null when the predicate is not a plain conjunction.
     */
    protected function conjunctiveWheres(array $wheres): ?array
    {
        $leaves = [];

        foreach ($wheres as $where) {
            $boolean = strtolower((string) ($where['boolean'] ?? 'and'));

            if (str_contains($boolean, 'or') || str_contains($boolean, 'not')) {
                return null;
            }

            if (($where['type'] ?? '') === 'Nested' && isset($where['query'])) {
                $inner = $this->conjunctiveWheres($where['query']->wheres ?? []);

                if ($inner !== null) {
                    array_push($leaves, ...$inner);
                }

                continue;
            }

            $leaves[] = $where;
        }

        return $leaves;
    }

    /**
     * Whether a `where` names the model's own shard key.
     *
     * A qualified column is only accepted for the model's own table: a join
     * can bring another table that has a column of the same name, and reading
     * its value as our shard key would pin the query to the wrong shard.
     *
     * @param string $column The column as the where holds it.
     * @param string $shardKey The shard key.
     * @param string $table The model's table.
     *
     * @return bool
     */
    protected function isShardKeyColumn(string $column, string $shardKey, string $table): bool
    {
        $parts = explode('.', $column);
        $name = array_pop($parts);

        if ($name !== $shardKey) {
            return false;
        }

        $qualifier = array_pop($parts);

        return $qualifier === null || $qualifier === $table;
    }

    /**
     * Whether a value can be handed to the strategy as a key.
     *
     * Expressions, closures and builders are all legal in a `where` and none
     * of them is a key we can resolve: they are answers the database has not
     * given yet.
     *
     * @param mixed $value The value from the where.
     *
     * @return bool
     */
    protected function isPinnableValue(mixed $value): bool
    {
        return is_int($value) || is_string($value);
    }

    /**
     * Create a replica builder for the specified connection.
     *
     * @param string $connection
     * @return self
     */
    protected function replicateForConnection(string $connection): self
    {
        $model = $this->getModel()->newInstance([], true)->setConnection($connection);
        $query = clone $this->getQuery();
        $query->connection = $model->getConnection();
        $builder = new self($query);

        /*
        | setModel() writes the model's table into `from` unconditionally,
        | which silently threw away a fromRaw() — a derived table, a CTE, a
        | VALUES list — while keeping the bindings it came with. The query
        | then read the plain table with the wrong number of placeholders,
        | and Postgres answered «Invalid parameter number», naming neither
        | the clause nor the call. So the clause is put back afterwards.
        */
        $from = $query->from;
        $bindings = $query->bindings['from'];

        $builder->setModel($model);

        $query->from = $from;
        $query->bindings['from'] = $bindings;
        $builder->singleConnection = true;
        $builder->withoutReplicas();
        $builder->setEagerLoads($this->getEagerLoads());
        $this->copyScopesTo($builder);

        return $builder;
    }

    /**
     * A per-shard copy with its global scopes applied, and taken off it.
     *
     * Eloquent applies a query's global scopes first and falls back to the
     * columns `get()` was given only when the scopes selected nothing. A
     * bounded read chooses its columns itself, so it has to let the scopes
     * speak before it does: otherwise the `*` it defaults to reaches the query
     * first, and a scope that narrows the select — a heavy column left out —
     * finds the columns taken and does nothing. Taken off once applied, or the
     * cursor would apply them a second time.
     *
     * @param string $connection
     * @return self
     */
    protected function scopedReplicaForConnection(string $connection): self
    {
        return $this->replicateForConnection($connection)->applyScopes()->withoutGlobalScopes();
    }

    /**
     * Carry the builder's global scopes over to a per-shard copy.
     *
     * Global scopes live on the builder and are applied lazily, so cloning the
     * query alone produced a copy with none of them: every fanned-out read
     * returned the rows its scopes existed to hide, soft-deleted ones first.
     *
     * The scope objects are passed rather than their constraints, because
     * withGlobalScope() re-runs extend() — which is what puts SoftDeletes'
     * delete callback and its macros back on the copy. Removals are carried
     * too, so withTrashed() on the original still means withTrashed() here.
     *
     * @param self $builder
     * @return void
     */
    protected function copyScopesTo(self $builder): void
    {
        foreach ($this->scopes as $identifier => $scope) {
            // the copy excludes replicas itself, whatever the original removed: carried
            // over as well, the scope put the same condition into every query twice
            if ($identifier === self::WITHOUT_REPLICAS_SCOPE) {
                continue;
            }

            $builder->withGlobalScope($identifier, $scope);
        }

        foreach ($this->removedScopes as $identifier) {
            $builder->withoutGlobalScope($identifier);
        }
    }

    /**
     * @inheritdoc
     *
     * The builder a nested condition is written on is a new one, and the key
     * stands on the query around it. It is told which query that is, so a
     * subquery inside `where(fn ($query) => ...)` finds the shard the way one
     * outside does. `orWhere()` and `whereNot()` come through here as well.
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        if (!$column instanceof Closure || $operator !== null) {
            // as many arguments as were given: two mean an equality, and Laravel tells by the count
            return parent::where(...func_get_args());
        }

        return parent::where(function (self $nested) use ($column): void {
            $nested->nestedIn = $this;
            $column($nested);
        }, null, null, $boolean);
    }

    /**
     * @inheritdoc
     *
     * A subquery on the shard this query's key names is handed over with the
     * base builder standing on that shard for the call. The subquery answers
     * `getConnection()` through `toBase()`, keyed, while the base builder
     * holds the model's default connection until the query runs; Laravel took
     * the two for different databases and prefixed the subquery's table with
     * the shard's database name — a schema that does not exist on PostgreSQL.
     * A subquery on another shard, or on none, is left as it always was.
     *
     * @param string $method
     * @param array<int, mixed> $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        $shard = $this->singleConnection || $this->readingSubqueryShard ? null : $this->subqueryShard($parameters);

        if ($shard === null) {
            return parent::__call($method, $parameters);
        }

        $connection = $this->getQuery()->connection;
        $this->getQuery()->connection = DB::connection($shard);

        try {
            return parent::__call($method, $parameters);
        } finally {
            $this->getQuery()->connection = $connection;
        }
    }

    /**
     * The shard this query's key names, when a subquery among the arguments stands on the same one.
     *
     * @param array<int, mixed> $parameters The call's arguments.
     * @return string|null
     */
    protected function subqueryShard(array $parameters): ?string
    {
        $subqueries = array_filter($parameters, static fn (mixed $one): bool => $one instanceof self);

        if ($subqueries === []) {
            return null;
        }

        $shard = $this->shardForSubquery();

        foreach ($subqueries as $subquery) {
            // connections are held once each by the manager, so the same shard is the same object
            if ($shard !== null && $subquery->getConnection() === DB::connection($shard)) {
                return $shard;
            }
        }

        return null;
    }

    /**
     * The shard a subquery of this query may stand on: the one its own key names, or the key of the query it is nested in.
     *
     * @return string|null
     */
    protected function shardForSubquery(): ?string
    {
        if ($this->readingSubqueryShard) {
            return null;
        }

        // the key is read through the model's scopes, and a scope may carry a subquery of its own: on the clones
        // that reading makes, the flag is already set, so the scope's call is forwarded as it always was
        $this->readingSubqueryShard = true;

        try {
            return $this->keyedShard() ?? $this->nestedIn?->shardForSubquery();
        } finally {
            $this->readingSubqueryShard = false;
        }
    }

    /**
     * Pin the builder to one shard connection.
     *
     * What makes colocation pay off. Setting the model's connection alone does
     * nothing here: every fan-out method checks $singleConnection first, so a
     * builder whose connection was chosen but not pinned still reads every
     * shard and merges. Relations call this once they know the shard for
     * certain; when they do not know it they leave the builder alone and the
     * fan-out answers.
     *
     * @param string $connection
     * @return static
     */
    public function onShardConnection(string $connection): static
    {
        $model = $this->getModel();
        $model->setConnection($connection);
        $this->getQuery()->connection = $model->getConnection();
        $this->singleConnection = true;

        return $this;
    }

    /**
     * @inheritdoc
     *
     * The query builder underneath, on the shard the query's own key names.
     * It returned the model's default connection whatever the key said, so a
     * keyed read through it — plain rows of expressions a model's casts would
     * misread, and Eloquent's own `rawValue()`, `implode()`, `aggregate()`,
     * which pass through it — came back from the wrong shard: empty, and
     * silently. Only `get()` and the methods declared here knew the shard.
     *
     * A query that names no key, or a key spread over several shards, has no
     * one connection to put it on and is left as it was: its SQL still
     * compiles for `toSql()` and as a subquery, and reading it is the caller's
     * fan-out to write. So is a keyed one while `pin_by_key` is off for a
     * rebalance, when no read is pinned by its key.
     */
    public function toBase()
    {
        $base = parent::toBase();
        $shard = $this->singleConnection ? null : $this->keyedShard();

        if ($shard === null) {
            return $base;
        }

        // the builder's own query when it has no scopes to apply: a copy, so the builder keeps its connection
        $base = clone $base;
        $base->connection = DB::connection($shard);

        return $base;
    }

    /**
     * The one shard the query's own key names: none when it names no key, or one spread over several shards.
     *
     * @return string|null
     */
    protected function keyedShard(): ?string
    {
        $pinned = $this->connectionsFromShardKey(app(ShardingManager::class)->connectionsFor($this->getModel()));

        return $pinned === null || count($pinned) !== 1 ? null : (string) array_key_first($pinned);
    }

    /**
     * @inheritdoc
     */
    public function get($columns = ['*'])
    {
        if ($this->singleConnection) {
            return parent::get($columns);
        }

        $this->refuseUnmergeableOrder('get');
        $this->refuseUnpinnedRawAggregate('get');

        if ($this->groupsSpanShards()) {
            return $this->getRegrouped($columns);
        }

        $limit = $this->getQuery()->limit;
        $offset = $this->getQuery()->offset;

        if ($limit !== null || $offset !== null) {
            $this->getQuery()->limit = null;
            $this->getQuery()->offset = null;

            return $this->getWithLimitAndOffset($limit, $offset, $columns);
        }

        $batches = $this->runOnConnections(function (string $name, array $config) use ($columns) {
            $builder = $this->replicateForConnection($name);
            $this->orderForMerge($builder);

            return $builder->get($columns)->all();
        });

        // the shards were read in parallel, so the merge runs over what is
        // already in memory rather than over open cursors
        $iterators = array_map(static fn (array $items): ArrayIterator => new ArrayIterator($items), $batches);

        return $this->getModel()->newCollection(
            iterator_to_array($this->mergeShardResults($iterators), false),
        );
    }

    /**
     * Execute the callback for each configured connection, leveraging Swoole when available.
     *
     * @template TValue
     *
     * @param callable(string, array<string, mixed>): TValue $callback
     * @return array<string, TValue>
     */
    protected function runOnConnections(callable $callback): array
    {
        $connections = $this->connections();

        if ($connections === []) {
            return [];
        }

        $tasks = [];

        foreach ($connections as $name => $config) {
            $tasks[$name] = fn () => $callback($name, $config);
        }

        return CoroutineDispatcher::run($tasks);
    }

    /**
     * @inheritdoc
     *
     * Every has/doesntHave/whereHas variant funnels through here, so this is
     * the one place the relation has to be checked.
     */
    public function has($relation, $operator = '>=', $count = 1, $boolean = 'and', ?Closure $callback = null)
    {
        if (!$this->singleConnection) {
            $this->refuseRelationAcrossGroups($relation, 'has');
        }

        return parent::has($relation, $operator, $count, $boolean, $callback);
    }

    /**
     * @inheritdoc
     *
     * The funnel for withCount, withSum, withMin, withMax, withAvg and
     * withExists.
     */
    public function withAggregate($relations, $column, $function = null)
    {
        if (!$this->singleConnection) {
            foreach ((array) $relations as $key => $value) {
                $this->refuseRelationAcrossGroups(
                    $value instanceof Closure ? $key : $value,
                    $function === null ? 'withAggregate' : "with{$function}",
                );
            }
        }

        return parent::withAggregate($relations, $column, $function);
    }

    /**
     * Refuse a relation whose rows are not on the shard the outer row is on.
     *
     * These compile into a correlated subquery, and a subquery runs on the
     * connection its outer query runs on. Under colocation the related rows
     * are there and the answer is right — which is the cost colocation exists
     * to remove, and the reason this is a check rather than a rewrite.
     *
     * Across colocation groups the subquery sees whichever related rows
     * happen to share the shard. Measured on two shards: whereHas matched one
     * parent of two, and withCount answered [1, 0] where the truth was
     * [1, 1]. It is refused rather than spread across the shards, for the
     * same reason a join is: collecting the matching parent keys from every
     * shard and feeding them back as a whereIn has no bound — the set is
     * every matching row, not a page — and a cap on it would work in
     * development and fail in production.
     *
     * @param Relation<*, *, *>|string $relation
     * @param string $method
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseRelationAcrossGroups(Relation|string $relation, string $method): void
    {
        foreach ($this->relationChain($relation) as $link) {
            if ($this->colocation()->holds($link)) {
                continue;
            }

            throw new UnsupportedCrossShardQuery(sprintf(
                '%s::%s() cannot ask about %s across shards: it compiles into a subquery that runs on one '
                . 'connection, and %s is not colocated with %s, so the subquery would only see the related rows '
                . 'that happen to share the shard. Colocate the two tables, or ask in two steps: read the keys '
                . 'first, then filter by them.',
                $this->getModel()::class,
                $method,
                is_string($relation) ? "'{$relation}'" : $link->getRelated()::class,
                $link->getRelated()::class,
                $link->getParent()::class,
            ));
        }
    }

    /**
     * The relations a nested name walks through, in order.
     *
     * `whereHas('parcels.buildings')` is two subqueries nested in each other,
     * and either of them can be the one that crosses groups.
     *
     * @param Relation<*, *, *>|string $relation
     * @return list<Relation<*, *, *>>
     */
    protected function relationChain(Relation|string $relation): array
    {
        if ($relation instanceof Relation) {
            return [$relation];
        }

        $chain = [];
        $builder = $this;

        foreach (explode('.', $relation) as $name) {
            // an alias is part of the name only for the aggregate methods
            $name = trim(explode(' as ', $name, 2)[0]);

            try {
                $link = $builder->getRelationWithoutConstraints($name);
            } catch (Throwable) {
                // not a relation this model has. Laravel raises the useful
                // error for that, and it should not be pre-empted by ours
                return $chain;
            }

            $chain[] = $link;
            $builder = $link->getRelated()->newQuery();
        }

        return $chain;
    }

    /**
     * @return Colocation
     */
    protected function colocation(): Colocation
    {
        return app(Colocation::class);
    }

    /**
     * @inheritdoc
     *
     * Emptying one shard is not emptying the table.
     */
    public function truncate(): void
    {
        if ($this->singleConnection) {
            $this->toBase()->truncate();

            return;
        }

        $this->runOnConnections(function (string $name): bool {
            $this->replicateForConnection($name)->toBase()->truncate();

            return true;
        });
    }

    /**
     * Choose the columns for one shard's query.
     *
     * Mirrors what Eloquent does on a single connection: the columns passed to
     * get() apply only when the query selected nothing of its own. Overwriting
     * unconditionally — which is what this used to do — dropped every
     * selectRaw() the caller had added, silently and only on the path a limit
     * takes.
     *
     * @param self $builder
     * @param array<int, mixed> $columns
     * @return void
     */
    protected function applySelect(self $builder, array $columns): void
    {
        if ($builder->getQuery()->columns === null) {
            $builder->select($columns);
        }

        $this->selectColumnsTheMergeOrdersBy($builder);
    }

    /**
     * Add the ordering columns to a narrowed select.
     *
     * The merge compares models, so a query that orders by a column it does
     * not select would be merged on a property that is null on every row —
     * which reads as "the order was ignored" and is impossible to see from
     * the outside. The rows come back carrying those columns; that is the
     * visible cost, and it is smaller than an order that quietly does nothing.
     *
     * Skipped when anything in the select is an expression: an alias defined
     * in the same select list cannot be re-selected, and there is no way to
     * tell from here whether the ordering column is one.
     *
     * @param self $builder
     * @return void
     */
    protected function selectColumnsTheMergeOrdersBy(self $builder): void
    {
        $columns = $builder->getQuery()->columns;

        if ($columns === null || $columns === []) {
            return;
        }

        foreach ($columns as $column) {
            if (!is_string($column)) {
                return;
            }

            if (str_contains($column, '*')) {
                return;
            }
        }

        $selected = array_map($this->bareColumn(...), $columns);

        foreach ($this->getQuery()->orders ?? [] as $order) {
            $column = $order['column'];
            $bare = $this->bareColumn($column);

            if (in_array($bare, $selected, true)) {
                continue;
            }

            $builder->addSelect($column);
            $selected[] = $bare;
        }
    }

    /**
     * A column name without its table.
     *
     * @param string $column
     * @return string
     */
    protected function bareColumn(string $column): string
    {
        return last(explode('.', $column));
    }

    /**
     * Refuse an order the merge cannot reproduce.
     *
     * compareModels() reads the ordering column off the models, so it can only
     * follow an order that names one. `orderByRaw` records no column at all —
     * reading one produced an undefined key and left the rows in whatever
     * order the shards happened to be visited, which is the quietest kind of
     * wrong. An expression is the same case wearing an object.
     *
     * @param string $method
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseUnmergeableOrder(string $method): void
    {
        foreach ($this->getQuery()->orders ?? [] as $order) {
            if (isset($order['column']) && is_string($order['column'])) {
                continue;
            }

            throw new UnsupportedCrossShardQuery(sprintf(
                '%s::%s() cannot follow a raw order across shards: the results are merged by comparing the models, '
                . 'so the order has to name a column. Order by a column name, or pin the query with '
                . 'onShardConnection().',
                $this->getModel()::class,
                $method,
            ));
        }
    }

    /**
     * The most rows a single shard can contribute to a bounded read.
     *
     * To produce the global rows [offset, offset + limit) the merge below
     * never needs more than that many rows from any one shard: a row that
     * lands in the global window is preceded there by every row that precedes
     * it on its own shard. So the database can stop counting at the bound
     * instead of returning the table.
     *
     * Null means there is no bound. Without a limit every row after the
     * offset may still be needed, and pdo_pgsql buffers whatever comes back,
     * so an unbounded read of a large shard is exactly as expensive as it
     * looks.
     *
     * @param int|null $limit
     * @param int|null $offset
     * @return int|null
     */
    protected function shardBound(?int $limit, ?int $offset): ?int
    {
        if ($limit === null) {
            return null;
        }

        return max(0, $offset ?? 0) + $limit;
    }

    /**
     * Order one shard's unbounded read the way the merge compares its rows.
     *
     * compareModels() falls back to the primary key when nothing was ordered,
     * and the merge only holds when every shard answers in that order. SQLite
     * answers in rowid order anyway, which hid this; Postgres answers in heap
     * order, and the merged rows came back interleaved.
     *
     * Left alone when there is no key to order by: a grouped, distinct or
     * aggregate select does not carry it, and Postgres refuses an order by a
     * column such a query does not select; a derived table from `fromRaw()`
     * may not have it at all. A union is ordered by the bare name, because
     * its order applies to the combined rows rather than to a table.
     *
     * @param self $builder
     * @return void
     */
    protected function orderForMerge(self $builder): void
    {
        $query = $this->getQuery();

        if (!empty($query->orders) || !empty($query->groups) || $query->distinct !== false
            || !is_string($query->from) || $this->isBareAggregate()) {
            return;
        }

        $key = $this->getModel()->getKeyName();
        $builder->orderBy(empty($query->unions) ? $builder->qualifyColumn($key) : $key);
    }

    /**
     * Constrain one shard's query to the rows the merge can still use.
     *
     * The ordering is applied here and not only in compareModels(), because
     * the two have to agree: a limit over an unordered query returns an
     * arbitrary subset, and merging arbitrary subsets gives an arbitrary
     * answer. compareModels() falls back to the primary key when nothing was
     * ordered, so the query does the same.
     *
     * @param self $builder
     * @param int|null $bound
     * @return void
     */
    protected function applyShardBound(self $builder, ?int $bound): void
    {
        if ($bound === null) {
            return;
        }

        /*
        | An aggregate over the whole result has one row and nothing to order
        | it by: Postgres refuses `order by id` on a query with no `group by`,
        | and going round it through `toBase()` would leave this builder behind.
        |
        | Only when the query names one shard. Unpinned, each shard answers
        | its own aggregate and the bound would keep whichever came first —
        | a sum over one shard presented as the sum over all of them. Those
        | still take the ordering, and the merge refuses them by other means.
        */
        if (empty($this->getQuery()->orders) && !($this->isBareAggregate() && $this->readsOneShard())) {
            $builder->orderBy($this->getModel()->getKeyName());
        }

        $builder->limit($bound);
    }

    /**
     * Whether a grouped read has groups that may hold rows on several shards.
     *
     * A group by the shard key does not: every row of one key lies on one
     * shard, so each shard answers whole groups and merging them is the
     * answer. Any other group — by a status, by a day — has a part on every
     * shard that holds a row of it, and the parts have to be put together.
     *
     * A union is left to the merge as it always was: which arm a row came
     * from is not something a group's parts can be matched by.
     *
     * @return bool
     */
    protected function groupsSpanShards(): bool
    {
        $query = $this->getQuery();

        if (empty($query->groups) || !empty($query->unions) || $this->readsOneShard()) {
            return false;
        }

        $model = $this->getModel();

        /*
        | While a rebalance moves rows one at a time, a key can have rows on
        | the shard it is leaving and on the one it is going to, so even a
        | group by the shard key has parts to put together.
        */
        if (!method_exists($model, 'getShardKey') || $this->rowsAreBeingMoved()) {
            return true;
        }

        foreach ($query->groups as $group) {
            if (is_string($group) && $this->isShardKeyColumn($group, $model->getShardKey(), $model->getTable())) {
                return false;
            }
        }

        return true;
    }

    /**
     * A grouped read whose groups span shards, with each group put back together.
     *
     * Every shard answers the query as written and returns its part of each
     * group. The parts are matched by everything selected that is not an
     * aggregate — that is what tells one group from another — and the
     * aggregates are combined the way each allows: sums and counts add up,
     * the smallest of the smallest is the smallest. The order and the limit
     * are the whole answer's, so they are applied here, after the groups are
     * whole: a shard's own top five is not the top five.
     *
     * What cannot be combined is refused rather than answered wrong — it
     * used to come back as one row per shard for the same group, which reads
     * as a result.
     *
     * @param array<int, mixed>|string $columns
     * @return \Illuminate\Database\Eloquent\Collection<int, \Illuminate\Database\Eloquent\Model>
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function getRegrouped($columns)
    {
        $query = $this->getQuery();

        if (!empty($query->havings)) {
            $this->refuseRegrouping('having filters a group by its aggregate, and a shard holds only a part of the group');
        }

        [$identity, $aggregates, $selected] = $this->regroupPlan($query->columns ?? Arr::wrap($columns));
        $this->refuseUntoldGroups($identity, $selected);

        foreach ($query->orders ?? [] as $order) {
            $name = $this->bareColumn((string) $order['column']);

            if (!in_array($name, $identity, true) && !isset($aggregates[$name])) {
                $this->refuseRegrouping(sprintf('it is ordered by %s, which is not selected, so the groups put together cannot be ordered by it', $name));
            }
        }

        $batches = $this->runOnConnections(function (string $name) use ($columns): array {
            $builder = $this->replicateForConnection($name)->reorder();
            $builder->getQuery()->limit = null;
            $builder->getQuery()->offset = null;

            return $builder->get($columns)->all();
        });

        $groups = [];

        foreach ($batches as $rows) {
            foreach ($rows as $row) {
                $attributes = $row->getAttributes();

                // every part is checked, not only one that meets another: whether a read is refused must not
                // depend on how its rows happen to lie
                foreach ($aggregates as $name => $function) {
                    $this->refuseAnUncombinablePart($function, $name, $attributes[$name] ?? null);
                }

                // serialised rather than JSON: a binary value — a UUID kept as bytes — is no UTF-8, and every
                // such identity would encode to the same `false`
                $key = serialize(array_map(
                    static fn (string $name): ?string => isset($attributes[$name]) ? (string) $attributes[$name] : null,
                    $identity,
                ));

                if (!isset($groups[$key])) {
                    $groups[$key] = $row;

                    continue;
                }

                $whole = $groups[$key]->getAttributes();

                foreach ($aggregates as $name => $function) {
                    $whole[$name] = $this->combineParts($function, $whole[$name] ?? null, $attributes[$name] ?? null);
                }

                $groups[$key]->setRawAttributes($whole, true);
            }
        }

        $rows = array_values($groups);

        if (!empty($query->orders)) {
            usort($rows, fn ($a, $b): int => $this->compareModels($a, $b));
        }

        if ($query->offset !== null || $query->limit !== null) {
            $rows = array_slice($rows, max(0, (int) $query->offset), $query->limit);
        }

        return $this->getModel()->newCollection($rows);
    }

    /**
     * What a grouped select tells a group by, and how each of its aggregates combines.
     *
     * @param array<int, mixed> $columns The select list.
     * @return array{0: list<string>, 1: array<string, 'sum'|'count'|'min'|'max'>, 2: list<string>} The names of the
     *     items that are not aggregates, each aggregate's function by its alias, and those items' expressions as
     *     written, lowercased and without their aliases.
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function regroupPlan(array $columns): array
    {
        $identity = [];
        $aggregates = [];
        $selected = [];

        foreach ($columns as $column) {
            $sql = $column instanceof Expression
                ? (string) $column->getValue($this->getQuery()->getGrammar())
                : (string) $column;

            foreach ($this->selectedItems($sql) as $item) {
                $item = trim($item);

                if ($item === '') {
                    continue;
                }

                if ($this->collapsesToOneRow($item)) {
                    $aggregate = $this->combinableAggregate($item);

                    if ($aggregate === null) {
                        $this->refuseRegrouping(sprintf(
                            '«%s» is not one of sum(…), count(…), min(…) or max(…) with an alias — an average, a distinct or a wrapped aggregate of a part is not a part of the whole. Select the sums and the counts and work it out from them',
                            $item,
                        ));
                    }

                    $aggregates[$aggregate[0]] = $aggregate[1];

                    continue;
                }

                $name = $this->selectedName($item);

                if ($name === null) {
                    $this->refuseRegrouping(sprintf('«%s» has no name to match the parts of a group by: select a column, or give the expression an alias', $item));
                }

                $identity[] = $name;
                $selected[] = $this->withoutAlias($item);
            }
        }

        return [$identity, $aggregates, $selected];
    }

    /**
     * A selected item as written, lowercased and without its alias.
     *
     * @param string $item One item of the select list.
     * @return string
     */
    protected function withoutAlias(string $item): string
    {
        return strtolower(trim((string) preg_replace('/\s+as\s+\S+\s*$/i', '', trim($item))));
    }

    /**
     * Refuse a grouped read that does not select what it groups by.
     *
     * The parts of a group are matched by what was selected. A group the
     * select list does not show cannot be told from its neighbour, and their
     * parts would be added into one. A group is shown under its own name or
     * under another: `groupBy('source')` beside `source as label` is told by
     * the label, and a raw group by the expression it repeats.
     *
     * @param list<string> $identity The names of the selected items that are not aggregates.
     * @param list<string> $selected Those items' expressions, lowercased and without their aliases.
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseUntoldGroups(array $identity, array $selected): void
    {
        $query = $this->getQuery();
        // a selected column without its table or its quotes: what a group by a column is matched against
        $columns = array_map(fn (string $item): string => $this->selectedName($item) ?? $item, $selected);

        foreach ($query->groups as $group) {
            $text = is_string($group) ? $group : (string) $group->getValue($query->getGrammar());

            $told = in_array(strtolower(trim($text)), $selected, true)
                || (is_string($group) && (in_array($this->bareColumn($group), $identity, true)
                    || in_array(strtolower($this->bareColumn($group)), $columns, true)));

            if (!$told) {
                $this->refuseRegrouping(sprintf(
                    'it groups by %s without selecting it, so the parts of one group cannot be told from those of the next',
                    $text,
                ));
            }
        }
    }

    /**
     * The alias and the function of an aggregate whose parts combine.
     *
     * Sums and counts add up; the smallest of the smallest is the smallest.
     * Nothing else does: an average of averages is an average only when the
     * parts are equal, a distinct count counts a value once per shard that
     * holds it, and a call wrapped around an aggregate was applied to a part.
     *
     * @param string $item One item of the select list.
     * @return array{0: string, 1: 'sum'|'count'|'min'|'max'}|null Null when it does not combine.
     */
    protected function combinableAggregate(string $item): ?array
    {
        $call = $this->callOf($item);

        if ($call === null) {
            return null;
        }

        [$function, $arguments, $rest] = $call;

        if (!in_array($function, ['sum', 'count', 'min', 'max'], true) || count($arguments) !== 1
            || preg_match('/^\s*distinct\b/i', $arguments[0]) === 1) {
            return null;
        }

        // an optional `filter (where …)`, which narrows what each shard adds up and so combines alike, then the alias
        if (preg_match('/^\s*(?:filter\s*\(.*\))?\s*as\s+["`\[]?([a-z_][a-z0-9_]*)["`\]]?\s*$/is', $rest, $match) !== 1) {
            return null;
        }

        /** @var 'sum'|'count'|'min'|'max' $function */
        return [$match[1], $function];
    }

    /**
     * The name a selected item that is not an aggregate is read by: its alias, or the column itself.
     *
     * @param string $item One item of the select list.
     * @return string|null Null for what has no single name — `*`, an expression without an alias.
     */
    protected function selectedName(string $item): ?string
    {
        if (preg_match('/\s+as\s+["`\[]?([a-z_][a-z0-9_]*)["`\]]?\s*$/i', $item, $match) === 1) {
            return $match[1];
        }

        if (preg_match('/^(?:["`\[]?[a-z_][a-z0-9_]*["`\]]?\.)?["`\[]?([a-z_][a-z0-9_]*)["`\]]?$/i', $item, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Refuse a part that cannot be combined the way the database would have.
     *
     * A sum has to be a number or a decimal written out, which is how a
     * driver hands over NUMERIC: anything else cannot be added exactly. The
     * smallest and the largest have to be numbers. A string is ordered by
     * the database in a way PHP cannot reproduce — a decimal and a date
     * arrive as strings, a text column holding «10» and «2» orders them as
     * text, and a collation orders words as its language does — so choosing
     * between two of them here would be a guess.
     *
     * @param 'sum'|'count'|'min'|'max' $function
     * @param string $name The aggregate's alias.
     * @param mixed $part One shard's part.
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseAnUncombinablePart(string $function, string $name, mixed $part): void
    {
        if ($part === null || $function === 'count' || is_int($part) || is_float($part)) {
            return;
        }

        if ($function === 'sum') {
            if (is_string($part) && preg_match('/^-?\d+(\.\d+)?$/', $part) === 1) {
                return;
            }

            $this->refuseRegrouping(sprintf('the sum «%s» came back as %s, which cannot be added up exactly', $name, get_debug_type($part)));
        }

        $this->refuseRegrouping(sprintf(
            '%s «%s» came back as %s, not as a number: the database orders a decimal, a date or a text its own way, which cannot be reproduced here. Take the %s of a number — an epoch, a value cast to a float',
            $function,
            $name,
            get_debug_type($part),
            $function,
        ));
    }

    /**
     * Two shards' parts of one aggregate, as one.
     *
     * A null is a shard that had nothing to add: SQL's own aggregates skip
     * nulls the same way, and a count is never null. The parts were checked
     * by `refuseAnUncombinablePart()` before they got here.
     *
     * @param 'sum'|'count'|'min'|'max' $function
     * @param mixed $whole What is gathered so far.
     * @param mixed $part The next shard's.
     * @return mixed
     */
    protected function combineParts(string $function, mixed $whole, mixed $part): mixed
    {
        if ($function === 'count') {
            return (int) $whole + (int) $part;
        }

        if ($whole === null || $part === null) {
            return $whole ?? $part;
        }

        return match ($function) {
            'sum' => $this->addExactly($whole, $part),
            'min' => $part < $whole ? $part : $whole,
            'max' => $part > $whole ? $part : $whole,
        };
    }

    /**
     * Two parts of a sum, added without losing what the database kept.
     *
     * Integers add as integers and floats as floats, which is what their
     * columns are. A decimal arrives as a string because no float holds it,
     * so it is added as written, digit by digit: `+` would turn
     * `9007199254740992.01` into a float and drop the hundredth.
     *
     * @param int|float|string $whole
     * @param int|float|string $part
     * @return int|float|string
     */
    protected function addExactly(int|float|string $whole, int|float|string $part): int|float|string
    {
        if (is_float($whole) || is_float($part)) {
            return (float) $whole + (float) $part;
        }

        if (is_int($whole) && is_int($part)) {
            // past the largest integer PHP adds into a float: that sum is written out instead
            $overflows = ($part > 0 && $whole > PHP_INT_MAX - $part) || ($part < 0 && $whole < PHP_INT_MIN - $part);

            return $overflows ? $this->addDecimals((string) $whole, (string) $part) : $whole + $part;
        }

        return $this->addDecimals((string) $whole, (string) $part);
    }

    /**
     * The sum of two decimals written out, exact and at the finer of their two scales.
     *
     * @param string $a Digits, with an optional sign and fraction.
     * @param string $b The same.
     * @return string
     */
    protected function addDecimals(string $a, string $b): string
    {
        $parse = static function (string $value): array {
            $negative = str_starts_with($value, '-');
            [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');

            return [$negative, $whole, $fraction];
        };

        [$negativeA, $wholeA, $fractionA] = $parse($a);
        [$negativeB, $wholeB, $fractionB] = $parse($b);

        // both as whole numbers of the finer unit
        $scale = max(strlen($fractionA), strlen($fractionB));
        $digitsA = ltrim($wholeA . str_pad($fractionA, $scale, '0'), '0');
        $digitsB = ltrim($wholeB . str_pad($fractionB, $scale, '0'), '0');

        $larger = strlen($digitsA) <=> strlen($digitsB) ?: strcmp($digitsA, $digitsB);

        if ($negativeA === $negativeB) {
            $digits = $this->addDigits($digitsA, $digitsB);
            $negative = $negativeA;
        } elseif ($larger === 0) {
            $digits = '';
            $negative = false;
        } else {
            $digits = $larger > 0 ? $this->subtractDigits($digitsA, $digitsB) : $this->subtractDigits($digitsB, $digitsA);
            $negative = $larger > 0 ? $negativeA : $negativeB;
        }

        $digits = str_pad(ltrim($digits, '0'), $scale + 1, '0', STR_PAD_LEFT);
        $sum = $scale === 0 ? $digits : substr($digits, 0, -$scale) . '.' . substr($digits, -$scale);

        return ($negative && trim($digits, '0') !== '' ? '-' : '') . $sum;
    }

    /**
     * Two numbers written as digits, added.
     *
     * @param string $a
     * @param string $b
     * @return string
     */
    protected function addDigits(string $a, string $b): string
    {
        $length = max(strlen($a), strlen($b));
        $a = str_pad($a, $length, '0', STR_PAD_LEFT);
        $b = str_pad($b, $length, '0', STR_PAD_LEFT);
        $carry = 0;
        $sum = '';

        for ($position = $length - 1; $position >= 0; $position--) {
            $digit = (int) $a[$position] + (int) $b[$position] + $carry;
            $carry = intdiv($digit, 10);
            $sum = ($digit % 10) . $sum;
        }

        return ($carry > 0 ? (string) $carry : '') . $sum;
    }

    /**
     * The smaller of two numbers written as digits, taken from the larger.
     *
     * @param string $larger
     * @param string $smaller
     * @return string
     */
    protected function subtractDigits(string $larger, string $smaller): string
    {
        $smaller = str_pad($smaller, strlen($larger), '0', STR_PAD_LEFT);
        $borrow = 0;
        $difference = '';

        for ($position = strlen($larger) - 1; $position >= 0; $position--) {
            $digit = (int) $larger[$position] - (int) $smaller[$position] - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $difference = ($digit + 10 * $borrow) . $difference;
        }

        return $difference;
    }

    /**
     * Whether a rebalance may be moving rows right now.
     *
     * `sharding.pin_by_key` is switched off for that window. Rows are moved
     * one at a time, so a key can have some of its rows on the shard it is
     * leaving and the rest on the one it is going to: nothing that rests on
     * «every row of one key lies on one shard» holds until it is over.
     *
     * @return bool
     */
    protected function rowsAreBeingMoved(): bool
    {
        return !(bool) config('sharding.pin_by_key', true);
    }

    /**
     * Refuse a grouped read whose groups cannot be put back together.
     *
     * @param string $reason
     * @return never
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseRegrouping(string $reason): never
    {
        throw new UnsupportedCrossShardQuery(sprintf(
            '%s: a grouped read cannot be put together across shards: %s. Group by the shard key as well, give the query its shard key, or pin it with onShardConnection().',
            $this->getModel()::class,
            $reason,
        ));
    }

    /**
     * Refuse a raw aggregate that no shard key pins.
     *
     * Every shard answers its own `sum(…)`, and there is no honest way to add
     * them up here: the rows carry whatever the select list named and nothing
     * says how to combine them. Ordering does not save it either — on SQLite
     * `order by id` over a query with no `group by` is accepted, and one
     * shard's row is then returned as the answer for all of them. The named
     * aggregates — count(), sum(), avg() — have their own paths and do
     * combine; this is for `selectRaw('sum(value) as total')`.
     *
     * @param string $method The method being called, for the message.
     *
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseUnpinnedRawAggregate(string $method): void
    {
        if (!$this->isBareAggregate() || $this->readsOneShard()) {
            return;
        }

        throw new UnsupportedCrossShardQuery(sprintf(
            '%s::%s() cannot combine a raw aggregate across shards: each shard answers its own, and nothing here says how to add them up. Give the shard key a single value with where(), pick the connection with onShardConnection(), or use count()/sum()/avg(), which combine.',
            $this->getModel()::class,
            $method,
        ));
    }

    /**
     * Whether this query resolves to a single shard.
     *
     * @return bool
     */
    protected function readsOneShard(): bool
    {
        if ($this->singleConnection) {
            return true;
        }

        /*
        | What the query will actually run on, not what its key could name.
        | With `pin_by_key` off for a rebalance, a keyed query still fans out
        | — so a raw aggregate is answered by every shard and the bound keeps
        | whichever row came first. It stays refused for that window, which
        | is the honest answer: there is no shard to attribute it to.
        */
        return count($this->connections()) === 1;
    }

    /**
     * The general-purpose aggregates: each answers once over every row given to it.
     *
     * Those of PostgreSQL, MySQL, SQLite and SQL Server. An ordered-set
     * aggregate is not listed, because it is told by its `within group`
     * rather than by its name. A project's own aggregates, made with
     * `create aggregate`, are added through `sharding.aggregates`.
     *
     * @var list<string>
     */
    protected const AGGREGATES = [
        // the five every engine has
        'count', 'sum', 'avg', 'min', 'max',
        // values collected into one
        'array_agg', 'string_agg', 'group_concat', 'listagg', 'xmlagg',
        'json_agg', 'jsonb_agg', 'json_agg_strict', 'jsonb_agg_strict',
        'json_object_agg', 'jsonb_object_agg', 'json_object_agg_strict', 'jsonb_object_agg_strict',
        'json_object_agg_unique', 'jsonb_object_agg_unique',
        'json_object_agg_unique_strict', 'jsonb_object_agg_unique_strict',
        'json_arrayagg', 'json_objectagg', 'json_group_array', 'json_group_object',
        'jsonb_group_array', 'jsonb_group_object', 'range_agg', 'range_intersect_agg',
        // logical and bitwise
        'bool_and', 'bool_or', 'every', 'bit_and', 'bit_or', 'bit_xor', 'checksum_agg',
        // statistics
        'stddev', 'stddev_pop', 'stddev_samp', 'std', 'stdev', 'stdevp',
        'variance', 'var_pop', 'var_samp', 'var', 'varp',
        'corr', 'covar_pop', 'covar_samp', 'regr_avgx', 'regr_avgy', 'regr_count',
        'regr_intercept', 'regr_r2', 'regr_slope', 'regr_sxx', 'regr_sxy', 'regr_syy',
        // the rest
        'total', 'count_big', 'any_value', 'approx_count_distinct',
    ];

    /**
     * The aggregates that are scalars when given more than one argument.
     *
     * SQLite's `max(value, 10)` answers per row, the way `greatest()` does.
     *
     * @var list<string>
     */
    protected const OVERLOADED = ['min', 'max'];

    /**
     * The functions that answer once per element, whatever they wrap.
     *
     * @var list<string>
     */
    protected const SET_RETURNING = [
        'unnest', 'generate_series', 'generate_subscripts',
        'json_array_elements', 'jsonb_array_elements',
        'json_array_elements_text', 'jsonb_array_elements_text',
        'json_each', 'jsonb_each', 'json_each_text', 'jsonb_each_text',
        'json_object_keys', 'jsonb_object_keys', 'jsonb_path_query',
        'regexp_matches', 'regexp_split_to_table', 'string_to_table',
    ];

    /**
     * The PostGIS functions that answer once over every row given to them.
     *
     * @var list<string>
     */
    protected const SPATIAL_AGGREGATES = [
        'st_collect', 'st_union', 'st_extent', 'st_memunion', 'st_memcollect',
        'st_polygonize', 'st_makeline', 'st_clusterintersecting',
        'st_clusterwithin', 'st_coverageunion',
    ];

    /**
     * The aggregates that are also scalars when given a second argument.
     *
     * @var list<string>
     */
    protected const SPATIAL_OVERLOADED = ['st_union', 'st_collect'];

    /**
     * The PostGIS functions that answer once per piece, whatever they wrap.
     *
     * @var list<string>
     */
    protected const SPATIAL_SET_RETURNING = [
        'st_dump', 'st_dumppoints', 'st_dumprings', 'st_dumpsegments',
        'st_subdivide', 'st_segmentize', 'st_voronoipolygons',
        'st_voronoilines', 'st_clusterdbscan', 'st_clusterkmeans',
    ];

    /**
     * Whether the query aggregates the whole result into one row.
     *
     * Every selected item is an aggregate call and nothing groups them, so
     * there is one row per shard and no column that could order it.
     *
     * @return bool
     */
    protected function isBareAggregate(): bool
    {
        $query = $this->getQuery();

        if (!empty($query->groups) || empty($query->columns)) {
            return false;
        }

        foreach ($query->columns as $column) {
            $sql = $column instanceof Expression
                ? (string) $column->getValue($query->getGrammar())
                : (string) $column;

            /*
            | Every selected item, and selectRaw hands them over as one
            | string: `count(*) as total, st_asewkt(st_collect(geom)) as hull`
            | is a single column here. Splitting on the commas that sit
            | outside parentheses is what tells them apart.
            */
            foreach ($this->selectedItems($sql) as $item) {
                if (!$this->collapsesToOneRow($item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether one selected item collapses every row into one.
     *
     * The aggregate has to be the outermost call, or sit under scalar calls
     * only: `st_asewkt(st_collect(geom))` and `coalesce(sum(value), 0)`
     * collapse because the aggregate inside does, while `st_astext(geom)`
     * answers per row. An aggregate is a known name, a name configured in
     * `sharding.aggregates`, or any call followed by `within group (…)`,
     * which only an ordered-set aggregate takes. A window turns any of them
     * back into one row per input row, so `sum(value) over (…)` is not one.
     *
     * @param string $item One item of the select list.
     *
     * @return bool
     */
    protected function collapsesToOneRow(string $item): bool
    {
        /*
        | A window turns an aggregate back into one row per input row, so
        | `sum(value) over (…)` collapses nothing. It is refused here rather
        | than left to the leading function name, which reads it as a plain
        | sum.
        */
        if (preg_match('/\)\s*over\s*(\(|\w)/i', $item) === 1) {
            return false;
        }

        $call = $this->callOf($item);

        if ($call === null) {
            return false;
        }

        [$function, $arguments, $rest] = $call;

        /*
        | `percentile_cont(0.5) within group (order by seconds)`: the clause
        | belongs to ordered-set aggregates alone — percentile_cont, mode, and
        | rank() or cume_dist() as hypothetical-set ones — so it says
        | "aggregate" whatever the function is called.
        */
        if (preg_match('/^\s*within\s+group\s*\(/i', $rest) === 1) {
            return true;
        }

        /*
        | Some are aggregates over one argument and scalars over more:
        | SQLite's `max(value, 10)` and PostGIS's `st_union(a, b)` answer per
        | row, and calling them collapsing would refuse an ordinary query and
        | drop the ordering from a pinned one. Over several arguments they are
        | read as the scalar wrappers they are, below.
        */
        $scalar = in_array($function, [...self::OVERLOADED, ...self::SPATIAL_OVERLOADED], true)
            && count($arguments) > 1;

        if (!$scalar && in_array($function, $this->aggregateNames(), true)) {
            return true;
        }

        // set-returning, so nothing inside it can make the result one row
        if (in_array($function, [...self::SET_RETURNING, ...self::SPATIAL_SET_RETURNING], true)) {
            return false;
        }

        /*
        | A scalar wrapper around an aggregate, at whatever depth it sits:
        | `st_x(st_centroid(st_collect(geom)))` and `round(avg(value), 2)` are
        | one row because the aggregate is, and the scalars around it each
        | answer once.
        */
        foreach ($arguments as $argument) {
            if ($this->collapsesToOneRow($argument)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every name this query treats as an aggregate.
     *
     * The package's own and those a project adds in `sharding.aggregates`,
     * lowercased, since SQL does not tell `SUM` from `sum`.
     *
     * @return list<string>
     */
    protected function aggregateNames(): array
    {
        $configured = array_map(
            static fn (mixed $name): string => strtolower((string) $name),
            array_values((array) config('sharding.aggregates', [])),
        );

        return [...self::AGGREGATES, ...self::SPATIAL_AGGREGATES, ...$configured];
    }

    /**
     * The call an expression starts with.
     *
     * @param string $item One item of the select list.
     *
     * @return array{0: string, 1: list<string>, 2: string}|null The lowercased
     *     name without its schema, the arguments, and whatever follows the
     *     closing parenthesis; null when the expression does not start with a
     *     call.
     */
    protected function callOf(string $item): ?array
    {
        if (preg_match('/^\s*(?:[a-z_][a-z0-9_]*\.)?([a-z_][a-z0-9_]*)\s*\(/i', $item, $match) !== 1) {
            return null;
        }

        $open = strlen($match[0]) - 1;
        $depth = 0;
        $length = strlen($item);

        for ($position = $open; $position < $length; $position++) {
            if ($item[$position] === '(') {
                $depth++;
            } elseif ($item[$position] === ')' && --$depth === 0) {
                return [
                    strtolower($match[1]),
                    $this->selectedItems(substr($item, $open + 1, $position - $open - 1)),
                    substr($item, $position + 1),
                ];
            }
        }

        return null;
    }

    /**
     * The items of a select list, split on the commas between them.
     *
     * @param string $sql The select list, as written.
     *
     * @return list<string>
     */
    protected function selectedItems(string $sql): array
    {
        $items = [];
        $depth = 0;
        $current = '';

        foreach (str_split($sql) as $character) {
            if ($character === '(') {
                $depth++;
            } elseif ($character === ')') {
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                $items[] = $current;
                $current = '';

                continue;
            }

            $current .= $character;
        }

        $items[] = $current;

        return $items;
    }

    /**
     * Retrieve models with a global limit and offset across shards.
     *
     * @param int|null $limit
     * @param int|null $offset
     * @param array<int, string> $columns
     * @return \Illuminate\Database\Eloquent\Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    protected function getWithLimitAndOffset(?int $limit, ?int $offset, array $columns)
    {
        $iterators = [];
        $bound = $this->shardBound($limit, $offset);

        foreach ($this->connections() as $name => $config) {
            $builder = $this->scopedReplicaForConnection($name);
            // a limit on the copy is a scope's: the caller's was taken off before the copy was made
            $scoped = $builder->getQuery()->limit;
            $this->applySelect($builder, $columns);
            $this->applyShardBound($builder, $bound);

            // and the scope has the last word, as it does in Eloquent, where scopes are applied last
            if ($scoped !== null) {
                $builder->limit($scoped);
            }
            $iterators[$name] = $builder->cursor()->getIterator();
        }

        return $this->getModel()->newCollection(
            $this->eagerLoadMerged($this->takeFromMerge($this->mergeShardResults($iterators), $limit, $offset)),
        );
    }

    /**
     * Run the eager loads over rows that were merged from several shards.
     *
     * The bounded reads collect their rows from per-shard cursors, and a
     * cursor does not eager-load — so `first()`, `take()` and `paginate()`
     * handed rows back with `with()` silently ignored, and every access to the
     * relation was a lazy query: an N+1 wearing the syntax that exists to
     * prevent it. `get()` without a bound never had the problem, because each
     * per-shard copy runs Eloquent's own `get()`, which eager-loads its own
     * batch.
     *
     * Run on this builder rather than per shard, because the rows in hand are
     * the merged page and nothing else: the relation sees the whole batch,
     * and its own eager pin decides whether the batch came from one shard.
     *
     * @param list<\Illuminate\Database\Eloquent\Model> $models
     * @return list<\Illuminate\Database\Eloquent\Model>
     */
    protected function eagerLoadMerged(array $models): array
    {
        if ($models === [] || $this->eagerLoad === []) {
            return $models;
        }

        return array_values($this->eagerLoadRelations($models));
    }

    /**
     * @inheritdoc
     *
     * The shards are read one row at a time and merged as they come, so the
     * ordering is the query's own rather than shard after shard.
     *
     * It is lazy in the sense the caller cares about — models are hydrated as
     * they are pulled — but note that pdo_pgsql buffers a result set on the
     * client, so this does not make an unbounded read of a large shard cheap.
     * Give the query a limit, or use chunkById() and pay one round trip per
     * chunk.
     */
    public function cursor()
    {
        if ($this->singleConnection) {
            return parent::cursor();
        }

        $this->refuseUnmergeableOrder('cursor');
        $this->refuseUnpinnedRawAggregate('cursor');

        // groups put back together are read whole: there is nothing to stream until every shard has answered
        if ($this->groupsSpanShards()) {
            return new LazyCollection(fn (): Generator => yield from $this->getRegrouped(['*']));
        }

        return new LazyCollection(function (): Generator {
            $iterators = [];

            foreach ($this->connections() as $name => $config) {
                $builder = $this->replicateForConnection($name);
                $this->orderForMerge($builder);
                $iterators[$name] = $builder->cursor()->getIterator();
            }

            yield from $this->mergeShardResults($iterators);
        });
    }

    /**
     * @inheritdoc
     *
     * Every column is read rather than just the two being plucked: the merge
     * orders by comparing the models, so a query ordered by a column that was
     * not selected would be merged by a property that is null everywhere.
     */
    public function pluck($column, $key = null)
    {
        if ($this->singleConnection) {
            return parent::pluck($column, $key);
        }

        $table = $this->getModel()->getTable();

        // not a static closure: the Expression branch needs the grammar, and
        // reaching for $this in a static one is a fatal the tests would only
        // hit on a raw column
        $name = fn ($value): string => Str::after(
            $value instanceof Expression ? (string) $value->getValue($this->getGrammar()) : (string) $value,
            "{$table}.",
        );

        return $this->get()->pluck($name($column), $key === null ? null : $name($key));
    }

    /**
     * Merge per-shard results into one stream ordered by the query's own order.
     *
     * The shards each answer in order, so the smallest unconsumed row across
     * them is the next row overall — the ordinary merge step, and the reason
     * a fanned-out read costs the page rather than the table.
     *
     * @param array<string, Iterator<int, \Illuminate\Database\Eloquent\Model>> $iterators
     * @return Generator<int, \Illuminate\Database\Eloquent\Model>
     */
    protected function mergeShardResults(array $iterators): Generator
    {
        $current = [];

        foreach ($iterators as $name => $iterator) {
            $iterator->rewind();

            if ($iterator->valid()) {
                $current[$name] = $iterator->current();
            }
        }

        while ($current !== []) {
            $candidate = null;
            $candidateKey = null;

            foreach ($current as $name => $model) {
                if ($candidate === null || $this->compareModels($model, $candidate) < 0) {
                    $candidate = $model;
                    $candidateKey = $name;
                }
            }

            yield $candidate;

            $iterators[$candidateKey]->next();

            if ($iterators[$candidateKey]->valid()) {
                $current[$candidateKey] = $iterators[$candidateKey]->current();
            } else {
                unset($current[$candidateKey]);
            }
        }
    }

    /**
     * Skip the offset and take the limit out of a merged stream.
     *
     * @param Generator<int, \Illuminate\Database\Eloquent\Model> $merged
     * @param int|null $limit
     * @param int|null $offset
     * @return list<\Illuminate\Database\Eloquent\Model>
     */
    protected function takeFromMerge(Generator $merged, ?int $limit, ?int $offset): array
    {
        $skip = max(0, $offset ?? 0);
        $items = [];

        foreach ($merged as $model) {
            if ($skip > 0) {
                $skip--;

                continue;
            }

            $items[] = $model;

            if ($limit !== null && count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * @inheritdoc
     */
    public function chunk($count, callable $callback)
    {
        if ($this->singleConnection) {
            return parent::chunk($count, $callback);
        }

        foreach ($this->connections() as $name => $config) {
            $builder = $this->replicateForConnection($name);
            $builder->chunk($count, $callback);
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function chunkById($count, callable $callback, $column = null, $alias = null)
    {
        if ($this->singleConnection) {
            return parent::chunkById($count, $callback, $column, $alias);
        }

        foreach ($this->connections() as $name => $config) {
            $builder = $this->replicateForConnection($name);
            $builder->chunkById($count, $callback, $column, $alias);
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function paginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null, $total = null)
    {
        if ($this->singleConnection) {
            return parent::paginate($perPage, $columns, $pageName, $page, $total);
        }

        $this->refuseUnmergeableOrder('paginate');
        $this->refuseUnpinnedRawAggregate('paginate');

        $page = $page ?: Paginator::resolveCurrentPage($pageName);
        $perPage = $perPage ?: $this->getModel()->getPerPage();

        $total = $total ?: 0;
        $iterators = [];
        $skip = max(0, ($page - 1) * $perPage);
        $bound = $this->shardBound($perPage, $skip);

        // counted in parallel, like every other fan-out. The cursors are
        // opened afterwards and in order, because they are consumed lazily
        // and outlive the dispatcher that would have created them
        $total += array_sum($this->runOnConnections(
            fn (string $name): int => (int) $this->replicateForConnection($name)->count(),
        ));

        foreach ($this->connections() as $name => $config) {
            // a fresh builder: the count above had to see the whole shard,
            // this one only the rows the page can reach
            $builder = $this->replicateForConnection($name);
            $this->applyShardBound($builder, $bound);
            $iterators[$name] = $builder->cursor()->getIterator();
        }

        $collection = $this->getModel()->newCollection(
            $this->eagerLoadMerged($this->takeFromMerge($this->mergeShardResults($iterators), $perPage, $skip)),
        );

        return new LengthAwarePaginator($collection, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * @inheritdoc
     *
     * Counts add up, so the shards are counted and the counts are summed.
     * Replicas are excluded by replicateForConnection(), without which a row
     * copied onto a second shard would be counted twice.
     */
    public function count($columns = '*')
    {
        if ($this->singleConnection) {
            return parent::count($columns);
        }

        $this->refuseUncombinableAggregate('count', $columns);

        return (int) array_sum($this->runOnConnections(
            fn (string $name): int => (int) $this->replicateForConnection($name)->count($columns),
        ));
    }

    /**
     * @inheritdoc
     */
    public function sum($column)
    {
        if ($this->singleConnection) {
            return parent::sum($column);
        }

        $this->refuseUncombinableAggregate('sum');

        return array_sum($this->runOnConnections(
            fn (string $name) => $this->replicateForConnection($name)->sum($column),
        ));
    }

    /**
     * @inheritdoc
     */
    public function min($column)
    {
        if ($this->singleConnection) {
            return parent::min($column);
        }

        return $this->extremeAcrossShards('min', $column);
    }

    /**
     * @inheritdoc
     */
    public function max($column)
    {
        if ($this->singleConnection) {
            return parent::max($column);
        }

        return $this->extremeAcrossShards('max', $column);
    }

    /**
     * @inheritdoc
     *
     * Deliberately not the average of the averages: that is only the average
     * when every shard holds the same number of rows, and shards do not. The
     * sums and the counts are collected instead and divided once.
     *
     * The divisor counts the column rather than the rows, because SQL AVG
     * ignores nulls and this has to answer what AVG would have answered.
     */
    public function avg($column)
    {
        if ($this->singleConnection) {
            return parent::avg($column);
        }

        /*
        | One shard answers the average itself. Split into a sum and a count
        | it would not, once grouped: they are two queries, and with no order
        | nothing makes their first rows the same group.
        */
        if ($this->readsOneShard()) {
            return $this->replicateForConnection((string) array_key_first($this->connections()))->avg($column);
        }

        $this->refuseUncombinableAggregate('avg');

        $parts = $this->runOnConnections(function (string $name) use ($column): array {
            $builder = $this->replicateForConnection($name);

            return ['sum' => $builder->sum($column), 'count' => (int) $builder->count($column)];
        });

        $counted = array_sum(array_column($parts, 'count'));

        if ($counted === 0) {
            return null;
        }

        return array_sum(array_column($parts, 'sum')) / $counted;
    }

    /**
     * @inheritdoc
     */
    public function average($column)
    {
        return $this->avg($column);
    }

    /**
     * @inheritdoc
     *
     * One shard is enough to answer yes, and every shard has to be asked
     * before answering no.
     */
    public function exists()
    {
        if ($this->singleConnection) {
            return parent::exists();
        }

        $answers = $this->runOnConnections(
            fn (string $name): bool => (bool) $this->replicateForConnection($name)->exists(),
        );

        return in_array(true, $answers, true);
    }

    /**
     * @inheritdoc
     */
    public function doesntExist()
    {
        if ($this->singleConnection) {
            return parent::doesntExist();
        }

        return !$this->exists();
    }

    /**
     * The smallest of the smallest, or the largest of the largest.
     *
     * @param 'min'|'max' $function
     * @param string $column
     * @return mixed
     */
    protected function extremeAcrossShards(string $function, string $column)
    {
        $this->refuseUncombinableAggregate($function);

        $values = array_filter(
            $this->runOnConnections(
                fn (string $name) => $this->replicateForConnection($name)->{$function}($column),
            ),
            static fn ($value): bool => $value !== null,
        );

        if ($values === []) {
            return null;
        }

        return $function === 'min' ? min($values) : max($values);
    }

    /**
     * Refuse an aggregate whose shards cannot be added back together.
     *
     * Everything here has the same shape: the shard's answer is not a part of
     * the whole answer, it is an answer to a different question. Summing those
     * produces a number that looks plausible and is wrong, which is the one
     * outcome worth throwing over.
     *
     * Only when there is more than one answer to add up. A query whose shard
     * key names one shard is not combined at all — its one shard answers the
     * question as asked — and refusing it turned `where('user_id', 5)
     * ->distinct()->count('letter_id')` into an error for no reason.
     *
     * One distinct aggregate does add up: a count of the shard key. Every row
     * of one key lies on one shard, so no shard counts a key another one
     * counted, and «how many people», asked of a table keyed by the person,
     * is the sum of what the shards answer.
     *
     * @param string $method
     * @param mixed $columns What a count counts, when the method is one.
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseUncombinableAggregate(string $method, mixed $columns = null): void
    {
        if ($this->readsOneShard()) {
            return;
        }

        $query = $this->getQuery();

        $reason = match (true) {
            !empty($query->groups) => 'a grouped aggregate has one value per group, and a group may have rows on several shards',
            !empty($query->havings) => 'having filters groups, and a group may have rows on several shards',
            $query->distinct !== false && !($method === 'count' && $this->countsTheShardKey($columns)) => 'a distinct aggregate would count a value once for every shard that holds it',
            !empty($query->unions) => 'a union is resolved by the connection it runs on',
            default => null,
        };

        if ($reason === null) {
            return;
        }

        throw new UnsupportedCrossShardQuery(sprintf(
            '%s::%s() cannot be combined across shards: %s. Give the query its shard key, or pin it with onShardConnection().',
            $this->getModel()::class,
            $method,
            $reason,
        ));
    }

    /**
     * Whether a distinct count counts the shard key and nothing else.
     *
     * `distinct()->count('user_id')` names it in the count; `distinct('user_id')->count()` names it in the
     * distinct, and Laravel counts the distinct's own columns whenever it has any, whatever the count was given.
     * Never while a rebalance runs.
     *
     * @param mixed $columns What the count was given.
     * @return bool
     */
    protected function countsTheShardKey(mixed $columns): bool
    {
        $model = $this->getModel();

        if (!method_exists($model, 'getShardKey')) {
            return false;
        }

        // a key partly moved is counted by the shard it is leaving and by the one it is going to
        if ($this->rowsAreBeingMoved()) {
            return false;
        }

        // columns given to distinct() are what gets counted, whatever count() was given
        $distinct = $this->getQuery()->distinct;
        $counted = is_array($distinct) ? $distinct : Arr::wrap($columns);

        return count($counted) === 1
            && is_string($counted[0])
            && $this->isShardKeyColumn($counted[0], $model->getShardKey(), $model->getTable());
    }

    /**
     * @inheritdoc
     *
     * Runs on every shard and reports the rows all of them touched together.
     * Not one transaction: there is no such thing across connections, and the
     * dispatcher lets every shard attempt the write before surfacing the first
     * failure, so a partial write is possible and is the honest outcome. It
     * beats the previous one, which was to write to a single shard chosen by
     * hashing an invented identifier and report that as the whole job.
     */
    public function update(array $values)
    {
        if ($this->singleConnection) {
            return parent::update($values);
        }

        $this->refuseBoundedWrite('update');
        $this->refuseShardKeyChange($values, 'update');

        return $this->writeAcrossShards(static fn (self $builder): int => (int) $builder->update($values));
    }

    /**
     * @inheritdoc
     *
     * A soft delete stays a soft delete: the per-shard copy is given the
     * model's global scopes, and registering SoftDeletes re-runs its extend(),
     * which is what puts the delete callback back on the copy.
     */
    public function delete()
    {
        if ($this->singleConnection) {
            return parent::delete();
        }

        $this->refuseBoundedWrite('delete');

        return $this->writeAcrossShards(static fn (self $builder): int => (int) $builder->delete());
    }

    /**
     * @inheritdoc
     */
    public function forceDelete()
    {
        if ($this->singleConnection) {
            return parent::forceDelete();
        }

        $this->refuseBoundedWrite('forceDelete');

        return $this->writeAcrossShards(static fn (self $builder): int => (int) $builder->forceDelete());
    }

    /**
     * @inheritdoc
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        if ($this->singleConnection) {
            return parent::increment($column, $amount, $extra);
        }

        $this->refuseBoundedWrite('increment');
        $this->refuseShardKeyChange([$column => $amount] + $extra, 'increment');

        return $this->writeAcrossShards(
            static fn (self $builder): int => (int) $builder->increment($column, $amount, $extra),
        );
    }

    /**
     * @inheritdoc
     */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        if ($this->singleConnection) {
            return parent::decrement($column, $amount, $extra);
        }

        $this->refuseBoundedWrite('decrement');
        $this->refuseShardKeyChange([$column => $amount] + $extra, 'decrement');

        return $this->writeAcrossShards(
            static fn (self $builder): int => (int) $builder->decrement($column, $amount, $extra),
        );
    }

    /**
     * @inheritdoc
     *
     * Declared here rather than left to the parent: Laravel 12's Eloquent
     * builder has no incrementEach(), so the call fell through to the query
     * builder of the model's default connection, and Laravel 13's goes through
     * toBase() without choosing a shard either — the counters of a sharded row
     * were added on a database that does not hold it.
     */
    public function incrementEach(array $columns, array $extra = [])
    {
        if ($this->singleConnection) {
            return $this->toBase()->incrementEach($columns, $this->addUpdatedAtColumn($extra));
        }

        $this->refuseBoundedWrite('incrementEach');
        $this->refuseShardKeyChange($columns + $extra, 'incrementEach');

        return $this->writeAcrossShards(
            static fn (self $builder): int => (int) $builder->incrementEach($columns, $extra),
        );
    }

    /**
     * @inheritdoc
     *
     * Declared here for the reason incrementEach() is.
     */
    public function decrementEach(array $columns, array $extra = [])
    {
        if ($this->singleConnection) {
            return $this->toBase()->decrementEach($columns, $this->addUpdatedAtColumn($extra));
        }

        $this->refuseBoundedWrite('decrementEach');
        $this->refuseShardKeyChange($columns + $extra, 'decrementEach');

        return $this->writeAcrossShards(
            static fn (self $builder): int => (int) $builder->decrementEach($columns, $extra),
        );
    }

    /**
     * @inheritdoc
     *
     * An upsert turns on a conflict, and a conflict is found only on the
     * connection the statement runs on. So it runs where the row it could
     * collide with is certain to be, in one of two shapes, and is refused in
     * every other rather than fanned out.
     *
     * The query's key names one shard and every row's key names it too: one
     * shard's statement, as it is for a read.
     *
     * Or the conflict itself names the shard key — `uniqueBy` carries it. Two
     * rows that collide on such a conflict hold the same key, so they belong
     * to the same shard: each row goes to the shard its key names and the
     * statement is repeated per shard, on that shard's rows alone. This is
     * the one case where splitting the statement loses nothing.
     *
     * A conflict that does not name the key cannot be split: the row it
     * would collide with may sit on a shard this row's statement never
     * reaches, and the upsert would insert a duplicate. Nor is one split on
     * MySQL or MariaDB, which choose the conflict themselves, or while a
     * rebalance is moving rows.
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if ($this->singleConnection) {
            return parent::upsert($values, $uniqueBy, $update);
        }

        // nothing to write is nothing to place, as it is for Eloquent's own
        if ($values === []) {
            return 0;
        }

        $shard = $this->keyedShard();

        if ($shard !== null && $this->rowsBelongTo($values, $shard)) {
            return (clone $this)->onShardConnection($shard)->upsert($values, $uniqueBy, $update);
        }

        /*
        | While a rebalance moves rows, the row a new one would collide with
        | may still lie on the shard its key is leaving: no statement is
        | split then, as no keyed one is pinned. And a query that names a
        | shard is taken at its word: rows of another one are refused, not
        | sent elsewhere.
        */
        $placed = $shard === null && !$this->rowsAreBeingMoved()
            ? $this->rowsByShard($values, (array) $uniqueBy)
            : null;

        if ($placed !== null) {
            $this->refuseAConflictTheDriverChooses(array_keys($placed));

            $tasks = [];

            foreach ($placed as $name => $rows) {
                $tasks[$name] = fn (): int => (int) $this->replicateForConnection($name)->upsert($rows, $uniqueBy, $update);
            }

            return (int) array_sum(CoroutineDispatcher::run($tasks));
        }

        throw new UnsupportedCrossShardQuery(sprintf(
            '%s::upsert() cannot be spread across shards: the conflict it turns on does not name the shard key, so '
            . 'the conflicting row may live on a shard this statement never reaches. Put the shard key into '
            . 'uniqueBy and into every row, which sends each row to its own shard; save the models one by one; or '
            . 'pin the call with onShardConnection().',
            $this->getModel()::class,
        ));
    }

    /**
     * Refuse to split an upsert on a driver that does not turn on the conflict it was given.
     *
     * Splitting rests on `uniqueBy`: the conflict names the shard key, so a
     * row can only collide with one of its own key. MySQL and MariaDB do not
     * read that argument — `on duplicate key update` turns on *any* unique
     * index of the table. A row could then collide by a column that knows
     * nothing of the key, the primary one first of all, with a row of
     * another key that happens to share the shard, and overwrite it; or miss
     * the row it should have met on another shard.
     *
     * @param list<string> $connections The shards the rows would go to.
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseAConflictTheDriverChooses(array $connections): void
    {
        foreach ($connections as $name) {
            $driver = DB::connection($name)->getDriverName();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) {
                continue;
            }

            throw new UnsupportedCrossShardQuery(sprintf(
                '%s::upsert() cannot be spread across shards on %s: the driver ignores uniqueBy and turns on any '
                . 'unique index of the table, so the conflict naming the shard key does not keep a row from '
                . 'colliding with one of another key. Give the query its shard key, save the models one by one, or '
                . 'pin the call with onShardConnection().',
                $this->getModel()::class,
                $driver,
            ));
        }
    }

    /**
     * The rows of an upsert gathered by the shard each one's key names.
     *
     * Null when they cannot be: the conflict does not carry the shard key,
     * or a row does not carry it.
     *
     * @param array<int|string, mixed> $values The rows, or one row.
     * @param list<string> $uniqueBy The columns the conflict turns on.
     * @return array<string, list<array<string, mixed>>>|null
     */
    protected function rowsByShard(array $values, array $uniqueBy): ?array
    {
        $model = $this->getModel();

        if (!method_exists($model, 'getShardKey') || $values === []) {
            return null;
        }

        $shardKey = $model->getShardKey();

        if (!in_array($shardKey, array_map(fn (mixed $column): string => $this->bareColumn((string) $column), $uniqueBy), true)) {
            return null;
        }

        $rows = is_array(reset($values)) ? $values : [$values];
        $manager = app(ShardingManager::class);
        $placed = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($shardKey, $row) || $row[$shardKey] === null) {
                return null;
            }

            $shard = $manager->connectionFor($model, $row[$shardKey])[0] ?? null;

            if ($shard === null) {
                return null;
            }

            $placed[$shard][] = $row;
        }

        return $placed;
    }

    /**
     * Whether every row carries a shard key that routes to this shard.
     *
     * A row without the key, or with one hashing elsewhere, would be written
     * where it does not belong and never be read back by its key.
     *
     * @param array<int|string, mixed> $values The rows, or one row.
     * @param string $shard The shard the query names.
     * @return bool
     */
    protected function rowsBelongTo(array $values, string $shard): bool
    {
        $model = $this->getModel();

        if (!method_exists($model, 'getShardKey') || $values === []) {
            return false;
        }

        $shardKey = $model->getShardKey();
        $rows = is_array(reset($values)) ? $values : [$values];
        $manager = app(ShardingManager::class);

        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($shardKey, $row) || $row[$shardKey] === null) {
                return false;
            }

            if (($manager->connectionFor($model, $row[$shardKey])[0] ?? null) !== $shard) {
                return false;
            }
        }

        return true;
    }

    /**
     * Repeat a write on every shard and add up what each of them touched.
     *
     * @param callable(self): int $write
     * @return int
     */
    protected function writeAcrossShards(callable $write): int
    {
        return (int) array_sum($this->runOnConnections(
            fn (string $name): int => $write($this->replicateForConnection($name)),
        ));
    }

    /**
     * Refuse a write the shards would each apply in full.
     *
     * `update ... limit 5` means five rows. Repeated on four shards it means
     * up to twenty, and nothing about the call says so.
     *
     * @param string $method
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseBoundedWrite(string $method): void
    {
        $query = $this->getQuery();

        if ($query->limit === null && $query->offset === null) {
            return;
        }

        throw new UnsupportedCrossShardQuery(sprintf(
            '%s::%s() cannot carry a limit across shards: every shard would apply it in full, so a limit of %s '
            . 'would touch that many rows per shard. Select the rows first, then write by their keys.',
            $this->getModel()::class,
            $method,
            var_export($query->limit, true),
        ));
    }

    /**
     * Refuse a write that would move a row to another shard.
     *
     * The shard key decides where the row lives. Changing it means deleting
     * the row here and inserting it there, which is not what an UPDATE does:
     * the row would keep sitting on a shard its key no longer points at, and
     * every later read would miss it.
     *
     * @param array<string, mixed> $values
     * @param string $method
     * @return void
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function refuseShardKeyChange(array $values, string $method): void
    {
        $model = $this->getModel();

        if (!method_exists($model, 'getShardKey')) {
            return;
        }

        $shardKey = $model->getShardKey();

        foreach (array_keys($values) as $column) {
            $name = last(explode('.', (string) $column));

            if ($name !== $shardKey) {
                continue;
            }

            throw new UnsupportedCrossShardQuery(sprintf(
                '%s::%s() cannot change %s: it is the shard key, and the row would have to move to another '
                . 'connection. Delete the row and create it again with the new key.',
                $model::class,
                $method,
                $shardKey,
            ));
        }
    }

    /**
     * @inheritdoc
     */
    public function firstOrCreate(array $attributes = [], Closure|array $values = [])
    {
        if ($instance = $this->firstMatching($attributes)) {
            return $instance;
        }

        if ($values instanceof Closure) {
            $values = $values();
        }

        return parent::create(array_merge($attributes, $values));
    }

    /**
     * @inheritdoc
     */
    public function updateOrCreate(array $attributes, Closure|array $values = [])
    {
        if ($values instanceof Closure) {
            $values = $values();
        }

        if ($instance = $this->firstMatching($attributes)) {
            $instance->fill($values);
            $instance->save();

            return $instance;
        }

        return parent::create(array_merge($attributes, $values));
    }

    /**
     * The first row matching the attributes, on the shards they point at.
     *
     * The attributes go onto this builder before the connections are chosen,
     * which is what lets `connections()` see the shard key among them and pin
     * the read. Added per shard copy instead — which is what this did — they
     * were invisible to the routing, and a `firstOrCreate(['tenant_id' => 5,
     * …])` read every shard to find a row whose key named one of them. The
     * same thing Eloquent's own `firstOrCreate()` does to its builder, for
     * the same reason.
     *
     * @param array<string, mixed> $attributes
     * @return \Illuminate\Database\Eloquent\Model|null
     */
    protected function firstMatching(array $attributes)
    {
        $this->where($attributes);

        foreach ($this->connections() as $name => $config) {
            $instance = $this->replicateForConnection($name)->first();

            if ($instance) {
                return $instance;
            }
        }

        return null;
    }

    /**
     * Compare two models based on the builder's order clauses.
     *
     * @param \Illuminate\Database\Eloquent\Model $a
     * @param \Illuminate\Database\Eloquent\Model $b
     */
    protected function compareModels($a, $b): int
    {
        $orders = $this->getQuery()->orders ?? [];

        if (!$orders) {
            $orders[] = ['column' => $this->getModel()->getKeyName(), 'direction' => 'asc'];
        }

        foreach ($orders as $order) {
            $column = $order['column'];
            $direction = strtolower($order['direction'] ?? 'asc');

            // the models carry bare attribute names, so orderBy('t.col')
            // has to be compared as 'col' rather than as a property nothing has
            $name = $this->bareColumn($column);

            $result = $a->{$name} <=> $b->{$name};

            if ($result === 0) {
                continue;
            }

            return $direction === 'desc' ? -$result : $result;
        }

        return 0;
    }

    /**
     * Run a callback inside a transaction on the shard this query names.
     *
     * A transaction lives on one connection, so the query has to name one:
     * its shard key with a single value, or `onShardConnection()` outright.
     * Two values are two shards and a transaction cannot span them, so this
     * refuses rather than guessing which to open.
     *
     * @param Closure $callback The work.
     * @param int $attempts How many times to retry on a deadlock.
     *
     * @return mixed What the callback returned.
     *
     * @throws UnsupportedCrossShardQuery When the query is not pinned to one shard.
     */
    public function transaction(Closure $callback, int $attempts = 1): mixed
    {
        return $this->pinnedConnection('transaction')->transaction($callback, $attempts);
    }

    /**
     * The one connection this query is pinned to.
     *
     * `onShardConnection()` names it outright. Otherwise the query's own
     * `where`s have to pin it, through the same reading `get()` uses, and to
     * exactly one primary.
     *
     * @param string $method The caller, for the message.
     *
     * @return ConnectionInterface
     *
     * @throws UnsupportedCrossShardQuery
     */
    protected function pinnedConnection(string $method): ConnectionInterface
    {
        if ($this->singleConnection) {
            return $this->getQuery()->getConnection();
        }

        $shard = $this->keyedShard();

        if ($shard === null) {
            throw new UnsupportedCrossShardQuery(sprintf(
                '%s() runs on one shard, and this query does not name one: give the shard key a single value with where(), or pick the connection with onShardConnection().',
                $method,
            ));
        }

        return DB::connection($shard);
    }
}
