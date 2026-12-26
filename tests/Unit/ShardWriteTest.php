<?php

namespace Allnetru\Sharding\Tests\Unit;

use Allnetru\Sharding\Exceptions\UnsupportedCrossShardQuery;
use Allnetru\Sharding\Models\Concerns\Shardable;
use Allnetru\Sharding\ShardingManager;
use Allnetru\Sharding\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Writes through a query that cannot name its shard.
 *
 * These ran against one randomly chosen shard, and delete() was the worst of
 * them: it removed the rows it could reach, left the others, and returned the
 * count it did remove — so it read as success.
 */
class ShardWriteTest extends TestCase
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
            Schema::connection($connection)->create('tickets', function (Blueprint $table): void {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('tenant_id')->nullable();
                // a name of the row's own inside its tenant: the conflict an upsert spread by its rows' keys turns on
                $table->string('code')->nullable();
                $table->integer('value');
                $table->boolean('is_replica')->default(false);
                $table->timestamp('deleted_at')->nullable();
                $table->unique(['tenant_id', 'code']);
            });
        }

        DB::connection('shard_1')->table('tickets')->insert([
            ['id' => 1, 'tenant_id' => 1, 'value' => 1, 'is_replica' => false, 'deleted_at' => null],
            ['id' => 3, 'tenant_id' => 1, 'value' => 3, 'is_replica' => false, 'deleted_at' => null],
        ]);

        DB::connection('shard_2')->table('tickets')->insert([
            ['id' => 2, 'tenant_id' => 2, 'value' => 2, 'is_replica' => false, 'deleted_at' => null],
            ['id' => 4, 'tenant_id' => 2, 'value' => 4, 'is_replica' => false, 'deleted_at' => null],
        ]);
    }

    protected function rowsOn(string $connection): int
    {
        return DB::connection($connection)->table('tickets')->count();
    }

    protected function liveOn(string $connection): int
    {
        return DB::connection($connection)->table('tickets')->whereNull('deleted_at')->count();
    }

    public function testUpdateReachesEveryShardAndReportsThemAll(): void
    {
        $touched = Ticket::where('value', '>', 0)->update(['value' => 99]);

        $this->assertSame(4, $touched);
        $this->assertSame(4, Ticket::where('value', 99)->count());
    }

    public function testUpdateStillRespectsItsWhere(): void
    {
        // the row lives on shard_2, and the update used to guess a shard
        $touched = Ticket::where('id', 4)->update(['value' => 40]);

        $this->assertSame(1, $touched);
        $this->assertSame(40, (int) Ticket::where('id', 4)->value('value'));
        $this->assertSame(1, (int) Ticket::where('id', 1)->value('value'));
    }

    public function testDeleteRemovesTheRowsOnEveryShard(): void
    {
        $removed = Ticket::where('value', '>', 0)->delete();

        $this->assertSame(4, $removed);
        $this->assertSame(0, $this->rowsOn('shard_1'));
        $this->assertSame(0, $this->rowsOn('shard_2'));
    }

    public function testASoftDeleteStaysSoftOnEveryShard(): void
    {
        $removed = SoftTicket::where('value', '>', 0)->delete();

        $this->assertSame(4, $removed);

        // the rows are still there, and all four are marked
        $this->assertSame(2, $this->rowsOn('shard_1'));
        $this->assertSame(2, $this->rowsOn('shard_2'));
        $this->assertSame(0, $this->liveOn('shard_1'));
        $this->assertSame(0, $this->liveOn('shard_2'));
        $this->assertSame(0, SoftTicket::count());
        $this->assertSame(4, SoftTicket::withTrashed()->count());
    }

    public function testRestoreReachesEveryShard(): void
    {
        SoftTicket::where('value', '>', 0)->delete();

        $restored = SoftTicket::withTrashed()->where('value', '>', 0)->restore();

        $this->assertSame(4, $restored);
        $this->assertSame(4, SoftTicket::count());
    }

    public function testForceDeleteReachesEveryShard(): void
    {
        SoftTicket::where('value', '>', 0)->delete();

        $removed = SoftTicket::withTrashed()->where('value', '>', 0)->forceDelete();

        $this->assertSame(4, $removed);
        $this->assertSame(0, $this->rowsOn('shard_1'));
        $this->assertSame(0, $this->rowsOn('shard_2'));
    }

    public function testIncrementAndDecrementReachEveryShard(): void
    {
        $this->assertSame(4, Ticket::where('value', '>', 0)->increment('value', 10));
        $this->assertSame(50, (int) Ticket::sum('value'));

        $this->assertSame(4, Ticket::where('value', '>', 0)->decrement('value', 10));
        $this->assertSame(10, (int) Ticket::sum('value'));
    }

    public function testIncrementEachAndDecrementEachReachEveryShard(): void
    {
        $this->assertSame(4, Ticket::where('value', '>', 0)->incrementEach(['value' => 10]));
        $this->assertSame(50, (int) Ticket::sum('value'));
        $this->assertSame(2, $this->rowsOn('shard_1'));
        $this->assertSame(2, $this->rowsOn('shard_2'));

        $this->assertSame(4, Ticket::where('value', '>', 0)->decrementEach(['value' => 10]));
        $this->assertSame(10, (int) Ticket::sum('value'));
    }

    public function testAPinnedIncrementEachTouchesOnlyItsShard(): void
    {
        $touched = Ticket::query()->onShardConnection('shard_1')->where('value', '>', 0)->incrementEach(['value' => 100]);

        $this->assertSame(2, $touched);
        $this->assertSame(210, (int) Ticket::sum('value'));
    }

    public function testIncrementEachCannotChangeTheShardKey(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/it is the shard key/');

        Ticket::where('value', '>', 0)->incrementEach(['value' => 1, 'tenant_id' => 1]);
    }

    public function testAWriteWithALimitIsRefused(): void
    {
        // five rows means five, not five per shard
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/cannot carry a limit across shards/');

        Ticket::where('value', '>', 0)->limit(1)->update(['value' => 99]);
    }

    public function testDeletingWithALimitIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);

        Ticket::where('value', '>', 0)->limit(1)->delete();
    }

    public function testChangingTheShardKeyIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/it is the shard key/');

        Ticket::where('value', '>', 0)->update(['tenant_id' => 7]);
    }

    public function testUpsertIsRefusedRatherThanSentToOneShard(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);
        $this->expectExceptionMessageMatches('/upsert\(\) cannot be spread across shards/');

        Ticket::query()->upsert([['id' => 9, 'tenant_id' => 1, 'value' => 9]], ['id'], ['value']);
    }

    public function testAKeyedUpsertRunsOnTheShardItsKeyNames(): void
    {
        $shard = app(ShardingManager::class)->connectionFor(new Ticket(), 1)[0];
        $other = $shard === 'shard_1' ? 'shard_2' : 'shard_1';
        $before = $this->rowsOn($other);

        Ticket::query()->where('tenant_id', 1)->upsert([
            ['id' => 1, 'tenant_id' => 1, 'value' => 10],
            ['id' => 9, 'tenant_id' => 1, 'value' => 9],
        ], ['id'], ['value']);

        $this->assertSame(10, DB::connection($shard)->table('tickets')->where('id', 1)->value('value'));
        $this->assertSame(9, DB::connection($shard)->table('tickets')->where('id', 9)->value('value'));
        $this->assertSame($before, $this->rowsOn($other));
    }

    public function testAKeyedUpsertWithARowOfAnotherShardIsRefused(): void
    {
        $manager = app(ShardingManager::class);
        $shard = $manager->connectionFor(new Ticket(), 1)[0];
        $elsewhere = 2;

        while ($manager->connectionFor(new Ticket(), $elsewhere)[0] === $shard) {
            $elsewhere++;
        }

        $this->expectException(UnsupportedCrossShardQuery::class);

        Ticket::query()->where('tenant_id', 1)->upsert([['id' => 9, 'tenant_id' => $elsewhere, 'value' => 9]], ['id'], ['value']);
    }

    /**
     * A conflict that names the shard key sends each row to its own shard.
     *
     * Rows that collide on such a conflict share the key, so they share the
     * shard: the statement split by shard finds every conflict it could.
     *
     * @return void
     */
    public function testAnUpsertWhoseConflictNamesTheShardKeyGoesToEachRowsShard(): void
    {
        $manager = app(ShardingManager::class);
        $home = fn (int $tenant): string => $manager->connectionFor(new Ticket(), $tenant)[0];

        // the fixture's rows, moved to where their keys name: the upsert has to find them there
        DB::connection('shard_1')->table('tickets')->delete();
        DB::connection('shard_2')->table('tickets')->delete();
        DB::connection($home(1))->table('tickets')->insert(['id' => 1, 'tenant_id' => 1, 'code' => 'a', 'value' => 1]);
        DB::connection($home(2))->table('tickets')->insert(['id' => 2, 'tenant_id' => 2, 'code' => 'a', 'value' => 2]);

        $tenants = [1, 2, 3, 4, 5, 6];
        $this->assertCount(2, array_unique(array_map($home, $tenants)), 'the fixture no longer spreads its tenants over both shards');

        $rows = [];

        foreach ($tenants as $tenant) {
            // the same name in every tenant: it collides inside its own tenant only
            $rows[] = ['id' => $tenant + 100, 'tenant_id' => $tenant, 'code' => 'a', 'value' => $tenant * 10];
        }

        Ticket::query()->upsert($rows, ['tenant_id', 'code'], ['value']);

        foreach ($tenants as $tenant) {
            $other = $home($tenant) === 'shard_1' ? 'shard_2' : 'shard_1';

            $this->assertSame($tenant * 10, (int) DB::connection($home($tenant))->table('tickets')->where('tenant_id', $tenant)->value('value'));
            $this->assertFalse(DB::connection($other)->table('tickets')->where('tenant_id', $tenant)->exists(), 'a row was written off its shard');
        }

        // the two that were there were updated in place, not doubled
        $this->assertSame(6, $this->rowsOn('shard_1') + $this->rowsOn('shard_2'));
        $this->assertSame(1, (int) DB::connection($home(1))->table('tickets')->where('tenant_id', 1)->value('id'));
        $this->assertSame(2, (int) DB::connection($home(2))->table('tickets')->where('tenant_id', 2)->value('id'));
    }

    /**
     * MySQL and MariaDB choose the conflict themselves, so nothing there keeps a split statement safe.
     *
     * `on duplicate key update` turns on any unique index of the table and ignores `uniqueBy`: a row could collide
     * by its primary key with a row of another tenant on the shard it is sent to, and overwrite it.
     *
     * @return void
     */
    public function testAnUpsertIsNotSpreadOnADriverThatChoosesTheConflictItself(): void
    {
        foreach (['mysql', 'mariadb'] as $driver) {
            // never connected to: the refusal comes before any statement
            config([
                'database.connections.shard_1' => ['driver' => $driver, 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '', 'prefix' => ''],
                'database.connections.shard_2' => ['driver' => $driver, 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '', 'prefix' => ''],
            ]);
            DB::purge('shard_1');
            DB::purge('shard_2');

            try {
                Ticket::query()->upsert([['id' => 9, 'tenant_id' => 5, 'code' => 'a', 'value' => 9]], ['tenant_id', 'code'], ['value']);
                $this->fail("an upsert was spread on {$driver}");
            } catch (UnsupportedCrossShardQuery $refused) {
                $this->assertStringContainsString("on {$driver}: the driver ignores uniqueBy", $refused->getMessage());
            }
        }
    }

    /**
     * While a rebalance moves rows, the row a new one would collide with may still lie on the shard its key is leaving.
     *
     * @return void
     */
    public function testAnUpsertIsNotSpreadWhileARebalanceMovesRows(): void
    {
        config(['sharding.pin_by_key' => false]);

        $this->expectException(UnsupportedCrossShardQuery::class);

        Ticket::query()->upsert([['id' => 9, 'tenant_id' => 5, 'code' => 'a', 'value' => 9]], ['tenant_id', 'code'], ['value']);
    }

    public function testASpreadUpsertOfOneRowAndOfNothing(): void
    {
        Ticket::query()->upsert(['id' => 9, 'tenant_id' => 5, 'code' => 'a', 'value' => 9], ['tenant_id', 'code'], ['value']);

        $shard = app(ShardingManager::class)->connectionFor(new Ticket(), 5)[0];

        $this->assertSame(9, (int) DB::connection($shard)->table('tickets')->where('id', 9)->value('value'));
        $this->assertSame(0, Ticket::query()->upsert([], ['tenant_id', 'code'], ['value']));
    }

    public function testASpreadUpsertWithARowMissingTheKeyIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);

        Ticket::query()->upsert([['id' => 8, 'tenant_id' => 1, 'code' => 'a', 'value' => 8], ['id' => 9, 'code' => 'b', 'value' => 9]], ['tenant_id', 'code'], ['value']);
    }

    public function testAKeyedUpsertIsNotSpreadToTheShardsOfForeignRows(): void
    {
        $manager = app(ShardingManager::class);
        $shard = $manager->connectionFor(new Ticket(), 1)[0];
        $elsewhere = 2;

        while ($manager->connectionFor(new Ticket(), $elsewhere)[0] === $shard) {
            $elsewhere++;
        }

        $this->expectException(UnsupportedCrossShardQuery::class);

        // the query said tenant 1; the conflict naming the key does not turn that into «wherever the rows belong»
        Ticket::query()->where('tenant_id', 1)->upsert([['id' => 9, 'tenant_id' => $elsewhere, 'code' => 'a', 'value' => 9]], ['tenant_id', 'code'], ['value']);
    }

    public function testAKeyedUpsertWithARowMissingTheKeyIsRefused(): void
    {
        $this->expectException(UnsupportedCrossShardQuery::class);

        Ticket::query()->where('tenant_id', 1)->upsert([['id' => 9, 'value' => 9]], ['id'], ['value']);
    }

    public function testAPinnedWriteKeepsTheOrdinaryBehaviour(): void
    {
        $touched = Ticket::query()->onShardConnection('shard_1')->where('value', '>', 0)->update(['value' => 99]);

        $this->assertSame(2, $touched);
        $this->assertSame(2, $this->rowsOn('shard_2'));
        $this->assertSame(0, DB::connection('shard_2')->table('tickets')->where('value', 99)->count());

        // pinned, so the shard was named on purpose and a limit means what it says
        $this->assertSame(
            1,
            Ticket::query()->onShardConnection('shard_1')->where('value', 99)->limit(1)->update(['value' => 5]),
        );
    }
}

class Ticket extends Model
{
    use Shardable;

    protected $table = 'tickets';
    public $timestamps = false;
    public $incrementing = false;
    protected $guarded = [];
    protected string $shardKey = 'tenant_id';
}

class SoftTicket extends Ticket
{
    use SoftDeletes;

    protected $table = 'tickets';
}
