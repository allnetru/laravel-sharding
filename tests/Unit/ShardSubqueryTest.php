<?php

namespace Allnetru\Sharding\Tests\Unit;

use Allnetru\Sharding\Models\Concerns\Shardable;
use Allnetru\Sharding\ShardBuilder;
use Allnetru\Sharding\ShardingManager;
use Allnetru\Sharding\Tests\TestCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A keyed subquery inside a query keyed the same way, on a shard other than the default connection.
 *
 * `whereIn('id', Item::query()->where('tenant_id', $t)->select('plot_id'))` is handed to the outer query's base
 * builder, which still holds the model's default connection, while the subquery answers `getConnection()` through
 * `toBase()` with the shard its key names. Laravel saw two databases and prefixed the subquery's table with the
 * shard's database name: on PostgreSQL a schema that does not exist, on SQLite a database that is not attached.
 */
class ShardSubqueryTest extends TestCase
{
    /** @var list<string> */
    protected array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        // files, not :memory:: two in-memory databases share one name, and the prefix never shows
        $this->files = [tempnam(sys_get_temp_dir(), 'shard1'), tempnam(sys_get_temp_dir(), 'shard2')];

        config([
            'database.connections.shard_1' => ['driver' => 'sqlite', 'database' => $this->files[0], 'prefix' => ''],
            'database.connections.shard_2' => ['driver' => 'sqlite', 'database' => $this->files[1], 'prefix' => ''],
            'sharding.connections' => ['shard_1' => ['weight' => 1], 'shard_2' => ['weight' => 1]],
        ]);

        app()->singleton(ShardingManager::class, fn () => new ShardingManager(config('sharding')));

        foreach (['shard_1', 'shard_2'] as $connection) {
            Schema::connection($connection)->create('plots', function (Blueprint $table): void {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('tenant_id');
                $table->boolean('is_replica')->default(false);
            });
            Schema::connection($connection)->create('plot_items', function (Blueprint $table): void {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('plot_id');
                $table->boolean('is_replica')->default(false);
            });
        }
    }

    protected function tearDown(): void
    {
        DB::purge('shard_1');
        DB::purge('shard_2');
        array_map(unlink(...), array_filter($this->files, is_file(...)));

        parent::tearDown();
    }

    /**
     * A tenant whose rows live away from the model's default connection, with one plot an item names and one it does not.
     */
    protected function tenantAway(): int
    {
        $default = (new SubqueryPlot())->getConnectionName();

        for ($tenant = 1; $tenant < 100; $tenant++) {
            $shard = app(ShardingManager::class)->connectionFor(new SubqueryPlot(), $tenant)[0];

            if ($shard !== $default) {
                DB::connection($shard)->table('plots')->insert([['id' => 1, 'tenant_id' => $tenant], ['id' => 2, 'tenant_id' => $tenant]]);
                DB::connection($shard)->table('plot_items')->insert(['id' => 10, 'tenant_id' => $tenant, 'plot_id' => 1]);

                return $tenant;
            }
        }

        $this->fail('every tenant landed on the default connection');
    }

    public function testAKeyedSubqueryRunsBesideItsOuterQuery(): void
    {
        $tenant = $this->tenantAway();

        $ids = SubqueryPlot::query()
            ->where('tenant_id', $tenant)
            ->whereIn('id', SubqueryPlotItem::query()->where('tenant_id', $tenant)->select('plot_id'))
            ->pluck('id')
            ->all();

        $this->assertSame([1], array_map('intval', $ids));
    }

    public function testAKeyedSubqueryInsideANestedConditionRunsThereToo(): void
    {
        $tenant = $this->tenantAway();
        $named = static fn (): Builder => SubqueryPlotItem::query()->where('tenant_id', $tenant)->select('plot_id');

        $either = SubqueryPlot::query()
            ->where('tenant_id', $tenant)
            ->where(static fn (Builder $nested): Builder => $nested->where('id', 7)->orWhereIn('id', $named()));
        $deeper = SubqueryPlot::query()
            ->where('tenant_id', $tenant)
            ->where('id', '>', 0)
            ->where(static fn (Builder $nested): Builder => $nested->where('id', 7)->orWhere(static fn (Builder $inner): Builder => $inner->whereIn('id', $named())));
        $not = SubqueryPlot::query()
            ->where('tenant_id', $tenant)
            ->whereNot(static fn (Builder $nested): Builder => $nested->whereIn('id', $named()));

        $this->assertSame([1], array_map('intval', $either->pluck('id')->all()));
        $this->assertSame([1], array_map('intval', $deeper->pluck('id')->all()));
        $this->assertSame([2], array_map('intval', $not->pluck('id')->all()));
    }

    public function testAPlainConditionIsForwardedWithAsManyArgumentsAsItWasGiven(): void
    {
        // an operator's sign given as the value to compare with
        $query = SubqueryPlot::query()->where('sign', '<')->orWhere('sign', '=');

        $this->assertSame(['<', '='], array_slice($query->getQuery()->getBindings(), 0, 2));
        $this->assertStringContainsString('"sign" = ? or "sign" = ?', $query->getQuery()->toSql());
    }

    public function testANestedConditionOfAPinnedQueryRunsOnItsShard(): void
    {
        $tenant = $this->tenantAway();
        $shard = app(ShardingManager::class)->connectionFor(new SubqueryPlot(), $tenant)[0];

        /** @var ShardBuilder<SubqueryPlot> $query */
        $query = SubqueryPlot::query();
        $ids = $query->onShardConnection($shard)
            ->where(static fn (Builder $nested): Builder => $nested->whereIn('id', SubqueryPlotItem::query()->where('tenant_id', $tenant)->select('plot_id')))
            ->pluck('id')
            ->all();

        $this->assertSame([1], array_map('intval', $ids));
    }

    public function testANestedSubqueryOfAnotherShardIsLeftAsItWas(): void
    {
        $tenant = $this->tenantAway();
        $default = (new SubqueryPlot())->getConnectionName();
        $other = collect(range(1, 100))->first(fn (int $one): bool => app(ShardingManager::class)->connectionFor(new SubqueryPlot(), $one)[0] === $default);
        $subquery = SubqueryPlotItem::query()->where('tenant_id', $tenant)->select('plot_id');

        // the outer query stands on the default shard and the subquery away from it: two databases, and the SQL says so
        $sql = SubqueryPlot::query()->where('tenant_id', $other)->where(static fn (Builder $nested): Builder => $nested->whereIn('id', $subquery))->toBase()->toSql();

        $away = app(ShardingManager::class)->connectionFor(new SubqueryPlot(), $tenant)[0];

        $this->assertStringContainsString(DB::connection($away)->getDatabaseName(), $sql);
    }

    public function testTheOuterQueryKeepsItsOwnConnectionAfterwards(): void
    {
        $tenant = $this->tenantAway();
        $query = SubqueryPlot::query()->where('tenant_id', $tenant);
        $before = $query->getQuery()->getConnection()->getName();

        $query->whereIn('id', SubqueryPlotItem::query()->where('tenant_id', $tenant)->select('plot_id'));

        $this->assertSame($before, $query->getQuery()->getConnection()->getName());
        $this->assertStringNotContainsString($this->files[1], $query->toBase()->toSql());
    }

    public function testAGlobalScopeCarryingASubqueryDoesNotResolveItselfForever(): void
    {
        $tenant = $this->tenantAway();

        // the scope's whereIn reaches __call while the key is being read through the scopes themselves
        $ids = ScopedSubqueryPlot::query()->where('tenant_id', $tenant)->pluck('id')->all();

        $this->assertSame([1], array_map('intval', $ids));
    }

    public function testAGlobalScopeNestingASubqueryDoesNotResolveItselfForeverEither(): void
    {
        $tenant = $this->tenantAway();

        $this->assertSame([1], array_map('intval', NestedScopedSubqueryPlot::query()->where('tenant_id', $tenant)->pluck('id')->all()));
    }

    public function testASubqueryOfNoKeyIsLeftAsItWas(): void
    {
        $tenant = $this->tenantAway();

        // the subquery names no key: nothing to put the outer query beside, and it compiles as it always did
        $sql = SubqueryPlot::query()->where('tenant_id', $tenant)->whereIn('id', SubqueryPlotItem::query()->select('plot_id'))->toBase()->toSql();

        $this->assertStringContainsString('"plot_items"', $sql);
        $this->assertStringNotContainsString($this->files[0] . '.', $sql);
    }
}

class SubqueryPlot extends Model
{
    use Shardable;

    protected $table = 'plots';

    protected $guarded = [];

    public $timestamps = false;

    protected string $shardKey = 'tenant_id';
}

class ScopedSubqueryPlot extends SubqueryPlot
{
    protected static function booted(): void
    {
        // only plots an item names, the subquery keyed by the tenant the outer query asks for
        static::addGlobalScope('with_items', static function (Builder $query): void {
            $tenant = collect($query->getQuery()->wheres)->firstWhere('column', 'tenant_id')['value'] ?? null;

            if ($tenant !== null) {
                $query->whereIn('id', SubqueryPlotItem::query()->where('tenant_id', $tenant)->select('plot_id'));
            }
        });
    }
}

class NestedScopedSubqueryPlot extends SubqueryPlot
{
    protected static function booted(): void
    {
        static::addGlobalScope('with_items', static function (Builder $query): void {
            $tenant = collect($query->getQuery()->wheres)->firstWhere('column', 'tenant_id')['value'] ?? null;

            if ($tenant !== null) {
                $query->where(static fn (Builder $nested): Builder => $nested->whereIn('id', SubqueryPlotItem::query()->where('tenant_id', $tenant)->select('plot_id')));
            }
        });
    }
}

class SubqueryPlotItem extends Model
{
    use Shardable;

    protected $table = 'plot_items';

    protected $guarded = [];

    public $timestamps = false;

    protected string $shardKey = 'tenant_id';
}
