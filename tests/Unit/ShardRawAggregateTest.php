<?php

namespace Allnetru\Sharding\Tests\Unit;

use Allnetru\Sharding\Exceptions\UnsupportedCrossShardQuery;
use Allnetru\Sharding\Models\Concerns\Shardable;
use Allnetru\Sharding\ShardingManager;
use Allnetru\Sharding\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A raw aggregate read with first() keeps its shard.
 *
 * `first()` is a limit, and a limit had the primary key added to it so the
 * merge across shards could compare rows. On an aggregate there is nothing to
 * order — Postgres refuses `order by id` on a query with no `group by` — and
 * the application worked around it with `toBase()`, which drops the routing
 * entirely: a tenant on the second shard was counted on the first and
 * answered zero over hundreds of rows.
 */
class ShardRawAggregateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.shard_1' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.shard_2' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'sharding.connections' => ['shard_1' => ['weight' => 1], 'shard_2' => ['weight' => 1]],
        ]);

        app()->singleton(ShardingManager::class, fn () => new ShardingManager(config('sharding')));

        foreach (['shard_1', 'shard_2'] as $connection) {
            Schema::connection($connection)->create('orders', function (Blueprint $table): void {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('tenant_id');
                $table->integer('value');
                $table->boolean('is_replica')->default(false);
            });
        }
    }

    public function testAnAggregateIsCountedOnTheKeysOwnShard(): void
    {
        [$mine, $other] = $this->shardsOf(7);

        DB::connection($mine)->table('orders')->insert([
            ['id' => 1, 'tenant_id' => 7, 'value' => 10],
            ['id' => 2, 'tenant_id' => 7, 'value' => 32],
        ]);

        // the other shard holds nothing of this tenant, and answering from it
        // is exactly the failure: zero over rows that are plainly there
        DB::connection($other)->table('orders')->insert(['id' => 3, 'tenant_id' => 8, 'value' => 99]);

        $sql = [];
        DB::connection($mine)->listen(static function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        $row = RawAggregatedOrder::query()
            ->where('tenant_id', 7)
            ->selectRaw('count(*) as total, sum(value) as summed')
            ->first();

        $this->assertSame(2, (int) $row->getAttribute('total'));
        $this->assertSame(42, (int) $row->getAttribute('summed'));

        // no ordering was added: Postgres refuses one here, and the workaround
        // that used to be needed for it dropped the routing
        $this->assertNotEmpty($sql);
        $this->assertStringNotContainsString('order by', strtolower(implode(' ', $sql)));
    }

    public function testAGroupedQueryKeepsItsOrdering(): void
    {
        [$mine] = $this->shardsOf(7);

        DB::connection($mine)->table('orders')->insert([
            ['id' => 1, 'tenant_id' => 7, 'value' => 10],
            ['id' => 2, 'tenant_id' => 7, 'value' => 10],
        ]);

        // grouped, so there is a column to order by and the bound still applies
        $rows = RawAggregatedOrder::query()
            ->where('tenant_id', 7)
            ->selectRaw('value, count(*) as total')
            ->groupBy('value')
            ->get();

        $this->assertSame(1, $rows->count());
        $this->assertSame(2, (int) $rows->first()->getAttribute('total'));
    }

    public function testAnUnpinnedAggregateIsNotAnsweredFromOneShard(): void
    {
        DB::connection('shard_1')->table('orders')->insert(['id' => 1, 'tenant_id' => 7, 'value' => 10]);
        DB::connection('shard_2')->table('orders')->insert(['id' => 2, 'tenant_id' => 8, 'value' => 32]);

        /*
        | No shard key, so every shard answers its own aggregate and nothing
        | here says how to add them up. Ordering does not save it — SQLite
        | accepts `order by id` over a query with no `group by` and one
        | shard's row would come back as the answer for all of them — so the
        | query is refused outright.
        */
        $this->expectException(UnsupportedCrossShardQuery::class);

        RawAggregatedOrder::query()
            ->selectRaw('sum(value) as summed')
            ->first();
    }

    public function testAWindowIsNotAnAggregateThatCollapses(): void
    {
        $builder = RawAggregatedOrder::query()->selectRaw('sum(value) over (order by id) as running');

        $collapses = new \ReflectionMethod($builder, 'collapsesToOneRow');
        $collapses->setAccessible(true);

        // a window answers one row per input row, and the leading `sum(` would
        // otherwise read it as an aggregate that collapses
        $this->assertFalse($collapses->invoke($builder, 'sum(value) over (order by id) as running'));
        $this->assertFalse($collapses->invoke($builder, 'st_astext(geom) as outline'));
        $this->assertTrue($collapses->invoke($builder, 'count(*) as total'));
        $this->assertTrue($collapses->invoke($builder, 'st_asewkt(st_collect(geom)) as hull'));

        // set-returning, so a wrapper around an aggregate is not one either
        $this->assertFalse($collapses->invoke($builder, 'st_dump(st_collect(geom)) as part'));
        $this->assertFalse($collapses->invoke($builder, 'st_dumppoints(st_union(geom)) as point'));

        // min and max are aggregates over one argument and scalars over two
        $this->assertTrue($collapses->invoke($builder, 'max(value) as highest'));
        $this->assertFalse($collapses->invoke($builder, 'max(value, 10) as adjusted'));
        $this->assertFalse($collapses->invoke($builder, 'min(value, other) as smaller'));

        // the aggregate at whatever depth the scalars around it put it: this
        // is the centre of an upload, and one level of wrapping missed it
        $this->assertTrue($collapses->invoke(
            $builder,
            "st_x(st_centroid(st_collect(coalesce(st_geomfromewkt(after->>'geom'), st_geomfromewkt(before->>'geom'))))) as lon",
        ));
        $this->assertFalse($collapses->invoke($builder, 'st_x(st_centroid(geom)) as lon'));
        $this->assertFalse($collapses->invoke($builder, 'st_dump(st_centroid(st_collect(geom))) as part'));

        // st_union and st_collect are scalars over two geometries, the way
        // min and max are over two numbers
        $this->assertFalse($collapses->invoke($builder, 'st_astext(st_centroid(st_union(geom, other))) as t'));
        $this->assertTrue($collapses->invoke($builder, 'st_astext(st_centroid(st_union(geom))) as t'));
    }

    public function testAnOrderedSetAggregateIsToldByItsWithinGroup(): void
    {
        $collapses = $this->classifier();

        // whatever the function is called: the clause is the ordered-set aggregate's alone
        $this->assertTrue($collapses('percentile_cont(0.5) within group (order by seconds_inside) as median'));
        $this->assertTrue($collapses('percentile_disc(array[0.25, 0.75]) within group (order by value) as quartiles'));
        $this->assertTrue($collapses('mode() within group (order by status) as usual'));
        $this->assertTrue($collapses('PERCENTILE_CONT(0.9) WITHIN GROUP (ORDER BY value DESC)'));

        // rank() and its kin are hypothetical-set aggregates with the clause, windows with over()
        $this->assertTrue($collapses('rank(10) within group (order by value) as place'));
        $this->assertTrue($collapses('cume_dist(10) within group (order by value)'));
        $this->assertFalse($collapses('rank() over (order by value) as place'));
        $this->assertFalse($collapses('dense_rank() over (partition by tenant_id order by value)'));

        // a filter after the clause, and a scalar around it, keep it one row
        $this->assertTrue($collapses('percentile_cont(0.5) within group (order by value) filter (where value > 0)'));
        $this->assertTrue($collapses('round(percentile_cont(0.5) within group (order by value)::numeric, 1) as median'));
    }

    public function testEveryFamilyOfAggregateCollapses(): void
    {
        $collapses = $this->classifier();

        foreach ([
            'array_agg(value order by id) as values',
            "string_agg(distinct name, ', ' order by name) as names",
            'group_concat(value) as listed',
            'json_agg(value) as listed',
            'jsonb_object_agg(name, value) as map',
            'json_arrayagg(value) as listed',
            'json_group_array(value) as listed',
            'bool_and(is_paid) as all_paid',
            'bool_or(is_paid) as any_paid',
            'every(is_paid) as all_paid',
            'bit_or(flags) as flags',
            'stddev_samp(value) as spread',
            'var_pop(value) as spread',
            'corr(value, other) as correlation',
            'regr_slope(value, other) as slope',
            'total(value) as summed',
            'SUM(value) AS summed',
        ] as $item) {
            $this->assertTrue($collapses($item), $item);
        }
    }

    public function testFilterDistinctAndWrappersKeepAnAggregateOneRow(): void
    {
        $collapses = $this->classifier();

        $this->assertTrue($collapses('count(*) filter (where value > 10) as large'));
        $this->assertTrue($collapses('count(distinct tenant_id) as tenants'));
        $this->assertTrue($collapses('coalesce(sum(value), 0) as summed'));
        $this->assertTrue($collapses('round(avg(value), 2) as average'));
        $this->assertTrue($collapses('cast(sum(value) as integer) as summed'));
        $this->assertTrue($collapses('greatest(max(value), max(other)) as highest'));
        $this->assertTrue($collapses('sum(value)::numeric / count(*) as average'));

        // a scalar around a column, a window around an aggregate and a set around one stay per row
        $this->assertFalse($collapses('coalesce(value, 0) as value'));
        $this->assertFalse($collapses('round(avg(value) over (partition by tenant_id), 2) as average'));
        $this->assertFalse($collapses('unnest(array_agg(value)) as value'));
        $this->assertFalse($collapses('jsonb_array_elements(jsonb_agg(value)) as value'));
        $this->assertFalse($collapses('coalesce((select max(value) from other), 0) as highest'));
        $this->assertFalse($collapses('value'));

        // min and max over several arguments are scalars, and read as wrappers
        $this->assertFalse($collapses('max(value, 10) as adjusted'));
        $this->assertTrue($collapses('max(sum(value), 10) as at_least'));
    }

    public function testAnAggregateOfTheProjectsOwnIsConfiguredByName(): void
    {
        $collapses = $this->classifier();

        $this->assertFalse($collapses('median(value) as middle'));

        config(['sharding.aggregates' => ['Median']]);

        $this->assertTrue($collapses('median(value) as middle'));
        $this->assertTrue($collapses('analytics.median(value) as middle'));
    }

    public function testAPinnedOrderedSetAggregateIsNotOrderedByTheKey(): void
    {
        [$mine] = $this->shardsOf(7);

        DB::connection($mine)->table('orders')->insert([
            ['id' => 1, 'tenant_id' => 7, 'value' => 10],
            ['id' => 2, 'tenant_id' => 7, 'value' => 32],
        ]);

        /*
        | SQLite has no `within group`, so the statement is read before it
        | runs: the regression was the `order by "orders"."id"` appended to
        | it, which PostgreSQL refuses with SQLSTATE 42803.
        */
        $sql = [];
        DB::connection($mine)->beforeExecuting(static function (string $query) use (&$sql): void {
            $sql[] = $query;
        });

        foreach (['get', 'first'] as $method) {
            try {
                RawAggregatedOrder::query()
                    ->where('tenant_id', 7)
                    ->selectRaw('percentile_cont(0.5) within group (order by value) as median, count(*) as visits')
                    ->{$method}();
            } catch (QueryException) {
                // the syntax SQLite lacks, which is not what is under test
            }
        }

        $this->assertCount(2, $sql);
        $this->assertStringNotContainsString('order by "orders"', strtolower(implode(' ', $sql)));
    }

    public function testAPinnedAggregateOfEveryKindReturnsItsRow(): void
    {
        [$mine] = $this->shardsOf(7);

        DB::connection($mine)->table('orders')->insert([
            ['id' => 1, 'tenant_id' => 7, 'value' => 10],
            ['id' => 2, 'tenant_id' => 7, 'value' => 32],
        ]);

        // an aggregate the database defines itself, named in the configuration
        $pdo = DB::connection($mine)->getPdo();
        $step = static fn (mixed $context, int $row, mixed $value): array => [...($context ?? []), $value];
        $finish = static function (mixed $context): float {
            $values = $context ?? [];
            sort($values);
            $middle = intdiv(count($values), 2);

            return count($values) % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
        };
        $pdo instanceof \Pdo\Sqlite
            ? $pdo->createAggregate('median', $step, $finish, 1)
            : $pdo->sqliteCreateAggregate('median', $step, $finish, 1);
        config(['sharding.aggregates' => ['median']]);

        $sql = [];
        DB::connection($mine)->listen(static function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        $rows = RawAggregatedOrder::query()
            ->where('tenant_id', 7)
            ->selectRaw('median(value) as middle, group_concat(value) as listed, coalesce(total(value), 0) as summed, count(*) filter (where value > 20) as large')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertEquals(21, $rows->first()->getAttribute('middle'));
        $this->assertSame(42, (int) $rows->first()->getAttribute('summed'));
        $this->assertSame(1, (int) $rows->first()->getAttribute('large'));
        $this->assertStringNotContainsString('order by', strtolower(implode(' ', $sql)));
    }

    public function testAnUnpinnedOrderedSetAggregateIsRefused(): void
    {
        DB::connection('shard_1')->table('orders')->insert(['id' => 1, 'tenant_id' => 7, 'value' => 10]);
        DB::connection('shard_2')->table('orders')->insert(['id' => 2, 'tenant_id' => 8, 'value' => 32]);

        // a median of medians is not the median: refused, as every raw aggregate is
        $this->expectException(UnsupportedCrossShardQuery::class);

        RawAggregatedOrder::query()
            ->selectRaw('percentile_cont(0.5) within group (order by value) as median')
            ->get();
    }

    public function testEveryBoundedReadRefusesTheSameQuery(): void
    {
        DB::connection('shard_1')->table('orders')->insert(['id' => 1, 'tenant_id' => 7, 'value' => 10]);
        DB::connection('shard_2')->table('orders')->insert(['id' => 2, 'tenant_id' => 8, 'value' => 32]);

        // paginate() and cursor() are bounded reads like get(): answering an
        // unpinned aggregate from whichever shard came first presents one
        // shard's sum as the total
        foreach (['get', 'first', 'cursor', 'paginate'] as $method) {
            $refused = false;

            try {
                $answer = RawAggregatedOrder::query()
                    ->selectRaw('sum(value) as summed')
                    ->{$method}();

                // cursor() is lazy, so the refusal waits for the first read
                if ($answer instanceof \Traversable) {
                    iterator_to_array($answer);
                }
            } catch (UnsupportedCrossShardQuery) {
                $refused = true;
            }

            $this->assertTrue($refused, sprintf('%s() answered an unpinned raw aggregate', $method));
        }
    }

    public function testARebalanceLeavesTheAggregateRefused(): void
    {
        [$mine] = $this->shardsOf(7);

        DB::connection($mine)->table('orders')->insert(['id' => 1, 'tenant_id' => 7, 'value' => 42]);

        /*
        | `pin_by_key` is turned off while a rebalance moves rows, and a keyed
        | query then fans out — so every shard answers its own aggregate and
        | there is no shard to attribute the total to. Refused, rather than
        | answered from whichever came first.
        */
        config(['sharding.pin_by_key' => false]);

        $this->expectException(UnsupportedCrossShardQuery::class);

        RawAggregatedOrder::query()
            ->where('tenant_id', 7)
            ->selectRaw('sum(value) as summed')
            ->first();
    }

    /**
     * The classifier of one select item, as a callable.
     *
     * @return \Closure(string): bool
     */
    protected function classifier(): \Closure
    {
        $builder = RawAggregatedOrder::query();
        $collapses = new \ReflectionMethod($builder, 'collapsesToOneRow');

        return static fn (string $item): bool => $collapses->invoke($builder, $item);
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function shardsOf(int $key): array
    {
        $mine = app(ShardingManager::class)->connectionFor(new RawAggregatedOrder(), $key)[0];

        return [$mine, $mine === 'shard_1' ? 'shard_2' : 'shard_1'];
    }
}

class RawAggregatedOrder extends Model
{
    use Shardable;

    protected $table = 'orders';

    protected $guarded = [];

    public $timestamps = false;

    protected string $shardKey = 'tenant_id';
}
