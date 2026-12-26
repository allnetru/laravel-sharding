<?php

namespace Allnetru\Sharding\Tests\Unit;

use Allnetru\Sharding\Exceptions\UnsupportedCrossShardQuery;
use Allnetru\Sharding\Models\Concerns\Shardable;
use Allnetru\Sharding\ShardingManager;
use Allnetru\Sharding\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A grouped read whose groups hold rows on several shards.
 *
 * `groupBy('source')->selectRaw('source, sum(credits) as credits')->get()`
 * names no shard, so every shard answered it — with its own part of each
 * group — and the parts came back side by side: two rows for one source, each
 * a plausible total. Nothing failed, and a caller keying the rows by the
 * group kept whichever part arrived last.
 *
 * The parts are put together here: matched by what the select list tells a
 * group by, their sums and counts added, the smallest and the largest chosen.
 * What cannot be put together is refused. A group by the shard key is left to
 * the merge, since every such group lies whole on one shard.
 */
class ShardRegroupTest extends TestCase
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
            Schema::connection($connection)->create('spendings', function (Blueprint $table): void {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('user_id');
                $table->string('source');
                $table->string('day');
                $table->integer('credits');
                $table->boolean('is_replica')->default(false);
            });
        }

        // two people on each shard, both sources on both shards
        $rows = [
            [1, 'chat', '2026-01-01', 10],
            [1, 'photo', '2026-01-01', 1],
            [2, 'chat', '2026-01-02', 20],
            [3, 'chat', '2026-01-01', 30],
            [4, 'photo', '2026-01-02', 4],
            [4, 'photo', '2026-01-03', 5],
        ];

        foreach ($rows as $index => [$user, $source, $day, $credits]) {
            DB::connection($this->shardOf($user))->table('spendings')->insert([
                'id' => $index + 1, 'user_id' => $user, 'source' => $source, 'day' => $day, 'credits' => $credits,
            ]);
        }

        $this->assertSame(
            ['shard_1', 'shard_2'],
            collect([1, 2, 3, 4])->map(fn (int $user): string => $this->shardOf($user))->unique()->sort()->values()->all(),
            'the fixture no longer spreads its people over both shards',
        );
    }

    protected function shardOf(int $user): string
    {
        return app(ShardingManager::class)->connectionFor(new Spending(), $user)[0];
    }

    public function testTheSumsOfAGroupsPartsAreAddedUp(): void
    {
        $rows = Spending::query()
            ->groupBy('source')
            ->selectRaw('source, sum(credits) as credits, count(*) as entries')
            ->orderByDesc('credits')
            ->get();

        $this->assertSame(['chat', 'photo'], $rows->pluck('source')->all(), 'one row a group, the greater first');
        $this->assertSame([60, 10], $rows->pluck('credits')->map(fn ($value): int => (int) $value)->all());
        $this->assertSame([3, 3], $rows->pluck('entries')->map(fn ($value): int => (int) $value)->all());
    }

    public function testTwoColumnsTellAGroupTogether(): void
    {
        $rows = Spending::query()
            ->groupBy('day', 'source')
            ->select(['day', 'source'])
            ->selectRaw('sum(credits) as credits')
            ->orderBy('day')
            ->orderBy('source')
            ->get();

        $this->assertSame(
            [['2026-01-01', 'chat', 40], ['2026-01-01', 'photo', 1], ['2026-01-02', 'chat', 20], ['2026-01-02', 'photo', 4], ['2026-01-03', 'photo', 5]],
            $rows->map(fn (Spending $row): array => [$row->day, $row->source, (int) $row->credits])->all(),
        );
    }

    public function testTheSmallestAndTheLargestAreChosenAcrossTheParts(): void
    {
        $row = Spending::query()
            ->groupBy('source')
            ->selectRaw('source, min(credits) as least, max(credits) as most')
            ->orderBy('source')
            ->first();

        $this->assertSame('chat', $row->source);
        $this->assertSame([10, 30], [$row->least, $row->most]);
    }

    /**
     * The smallest of two strings is the database's to say, not PHP's.
     *
     * A decimal and a date arrive as strings, a text column holding «10» and
     * «2» orders them as text while PHP compares them as numbers, and a
     * collation orders words as its language does. Refused whether or not two
     * parts meet, so the same query does not pass on one day's rows and fail
     * on the next.
     *
     * @return void
     */
    public function testAnExtremeOfStringsIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/min «first_day» came back as string/');

        Spending::query()->groupBy('source')->selectRaw('source, min(day) as first_day')->get();
    }

    public function testAGroupSelectedUnderAnotherNameIsToldByIt(): void
    {
        $rows = Spending::query()
            ->groupBy('source')
            ->selectRaw('source as label, sum(credits) as total')
            ->orderBy('label')
            ->get();

        $this->assertSame([['chat', 60], ['photo', 10]], $rows->map(fn (Spending $row): array => [$row->label, (int) $row->total])->all());

        $qualified = Spending::query()
            ->groupBy('spendings.source')
            ->selectRaw('spendings.source as label, count(*) as entries')
            ->orderBy('label')
            ->pluck('entries', 'label')
            ->all();

        $this->assertSame(['chat' => 3, 'photo' => 3], $qualified);
    }

    /**
     * Groups named by bytes that are no text keep apart.
     *
     * A UUID kept as sixteen bytes is no UTF-8, and JSON turned every such
     * name into the same `false`: unrelated groups were added into one.
     *
     * @return void
     */
    public function testGroupsNamedByBytesKeepApart(): void
    {
        foreach (['shard_1', 'shard_2'] as $connection) {
            DB::connection($connection)->table('spendings')->delete();
        }

        $id = 0;

        foreach ([1, 2, 3, 4] as $user) {
            foreach (["\xff\x01", "\xfe\x01"] as $source) {
                DB::connection($this->shardOf($user))->table('spendings')->insert([
                    'id' => ++$id, 'user_id' => $user, 'source' => $source, 'day' => '2026-01-01', 'credits' => $source === "\xff\x01" ? 1 : 100,
                ]);
            }
        }

        $rows = Spending::query()->groupBy('source')->selectRaw('source, sum(credits) as credits')->orderBy('credits')->get();

        $this->assertSame([4, 400], $rows->pluck('credits')->map(fn ($value): int => (int) $value)->all());
        $this->assertSame(["\xff\x01", "\xfe\x01"], $rows->pluck('source')->all());
    }

    /**
     * A decimal is added as written, not through a float.
     *
     * @return void
     */
    public function testSumsAreAddedWithoutLosingWhatTheDatabaseKept(): void
    {
        $add = new \ReflectionMethod(Spending::query(), 'addExactly');
        $builder = Spending::query();

        $cases = [
            ['9007199254740992.01', '0.01', '9007199254740992.02'],
            ['0.1', '0.02', '0.12'],
            ['99', '1', '100'],
            ['-5.50', '2.25', '-3.25'],
            ['2.25', '-5.50', '-3.25'],
            ['1.5', '-1.5', '0.0'],
            ['-0.5', '-0.5', '-1.0'],
            ['0.00', '0', '0.00'],
            ['1000', '-0.001', '999.999'],
            [7, '0.5', '7.5'],
            [PHP_INT_MAX, 1, '9223372036854775808'],
            [PHP_INT_MIN, -1, '-9223372036854775809'],
        ];

        foreach ($cases as [$whole, $part, $sum]) {
            $this->assertSame($sum, $add->invoke($builder, $whole, $part), "{$whole} + {$part}");
        }

        $this->assertSame(5, $add->invoke($builder, 2, 3));
        $this->assertSame(2.75, $add->invoke($builder, 2.5, 0.25));
    }

    /**
     * While a rebalance moves rows, a key can lie on two shards: a group by it has parts too.
     *
     * @return void
     */
    public function testARebalanceLeavesNoGroupWholeOnOneShard(): void
    {
        // one of the first person's rows, caught on the other shard half-way through a move
        $away = $this->shardOf(1) === 'shard_1' ? 'shard_2' : 'shard_1';
        DB::connection($away)->table('spendings')->insert(['id' => 50, 'user_id' => 1, 'source' => 'chat', 'day' => '2026-01-04', 'credits' => 100]);

        config(['sharding.pin_by_key' => false]);

        $rows = Spending::query()->groupBy('user_id')->selectRaw('user_id, sum(credits) as credits')->orderBy('user_id')->get();

        $this->assertSame([1, 2, 3, 4], $rows->pluck('user_id')->map(fn ($value): int => (int) $value)->all(), 'one row a person, not one a shard');
        $this->assertSame(111, (int) $rows[0]->credits);

        $this->expectException(UnsupportedCrossShardQuery::class);

        Spending::query()->groupBy('user_id')->selectRaw('user_id, avg(credits) as mean')->get();
    }

    public function testTheOrderAndTheLimitAreTheWholeAnswersOwn(): void
    {
        // by day the greatest is the first of January, 41, and no shard holds more than 31 of it
        $top = Spending::query()
            ->groupBy('day')
            ->selectRaw('day, sum(credits) as credits')
            ->orderByDesc('credits')
            ->limit(1)
            ->get();

        $this->assertCount(1, $top);
        $this->assertSame(['2026-01-01', 41], [$top[0]->day, (int) $top[0]->credits]);

        $second = Spending::query()
            ->groupBy('day')
            ->selectRaw('day, sum(credits) as credits')
            ->orderByDesc('credits')
            ->offset(1)
            ->limit(5)
            ->pluck('day')
            ->all();

        $this->assertSame(['2026-01-02', '2026-01-03'], $second);
    }

    public function testAFilterInsideAnAggregateCombinesLikeTheAggregate(): void
    {
        // sqlite and postgres both take `filter (where …)`
        $rows = Spending::query()
            ->groupBy('source')
            ->selectRaw("source, sum(credits) filter (where day = '2026-01-01') as on_the_first")
            ->orderBy('source')
            ->get();

        $this->assertSame([40, 1], $rows->pluck('on_the_first')->map(fn ($value): int => (int) $value)->all());
    }

    public function testAGroupByTheShardKeyIsLeftToTheMerge(): void
    {
        // an average does not combine, and does not have to: every person's rows lie on one shard
        $rows = Spending::query()
            ->groupBy('user_id')
            ->selectRaw('user_id, avg(credits) as mean, sum(credits) as credits')
            ->orderByDesc('credits')
            ->limit(2)
            ->get();

        $this->assertSame([3, 2], $rows->pluck('user_id')->map(fn ($value): int => (int) $value)->all());
        $this->assertSame([30, 20], $rows->pluck('credits')->map(fn ($value): int => (int) $value)->all());
    }

    public function testAKeyedGroupedReadIsItsShardsOwn(): void
    {
        $rows = Spending::query()
            ->where('user_id', 4)
            ->groupBy('source')
            ->selectRaw('source, avg(credits) as mean')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(4.5, (float) $rows[0]->mean, 0.001);
    }

    public function testAnAverageOfPartsIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/avg\(credits\) as mean/');

        Spending::query()->groupBy('source')->selectRaw('source, avg(credits) as mean')->get();
    }

    public function testADistinctCountOfPartsIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);

        Spending::query()->groupBy('source')->selectRaw('source, count(distinct user_id) as people')->get();
    }

    public function testAWrappedAggregateIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);

        Spending::query()->groupBy('source')->selectRaw('source, coalesce(sum(credits), 0) as credits')->get();
    }

    public function testAGroupThatIsNotSelectedIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/groups by source without selecting it/');

        Spending::query()->groupBy('source')->selectRaw('sum(credits) as credits')->get();
    }

    public function testAHavingClauseIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/having filters a group/');

        Spending::query()->groupBy('source')->selectRaw('source, sum(credits) as credits')->havingRaw('sum(credits) > 10')->get();
    }

    public function testAnOrderByWhatIsNotSelectedIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);

        Spending::query()->groupBy('source')->selectRaw('source, sum(credits) as credits')->orderBy('day')->get();
    }

    public function testARawGroupIsToldByTheExpressionItSelects(): void
    {
        $rows = Spending::query()
            ->groupByRaw('substr(day, 1, 7)')
            ->selectRaw('substr(day, 1, 7) as month, sum(credits) as credits')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame(['2026-01', 70], [$rows[0]->month, (int) $rows[0]->credits]);
    }

    public function testACursorReadsTheGroupsWhole(): void
    {
        $rows = Spending::query()
            ->groupBy('source')
            ->selectRaw('source, sum(credits) as credits')
            ->orderBy('source')
            ->cursor()
            ->map(fn (Spending $row): array => [$row->source, (int) $row->credits])
            ->all();

        $this->assertSame([['chat', 60], ['photo', 10]], $rows);
    }
}

class Spending extends Model
{
    use Shardable;

    protected $table = 'spendings';

    protected string $shardKey = 'user_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
