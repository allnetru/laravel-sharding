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
            ->selectRaw('source, min(credits) as least, max(credits) as most, min(day) as first_day')
            ->orderBy('source')
            ->first();

        $this->assertSame('chat', $row->source);
        $this->assertSame([10, 30, '2026-01-01'], [(int) $row->least, (int) $row->most, $row->first_day]);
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
