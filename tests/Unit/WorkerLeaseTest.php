<?php

namespace Allnetru\Sharding\Tests\Unit;

use Allnetru\Sharding\IdGenerators\SnowflakeStrategy;
use Allnetru\Sharding\IdGenerators\WorkerLease;
use Allnetru\Sharding\Tests\TestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class WorkerLeaseTest extends TestCase
{
    /**
     * The lease options every test leases with.
     *
     * @var array{store: string, ttl: int, retry: int, prefix: string}
     */
    protected array $options = ['store' => 'array', 'ttl' => 60, 'retry' => 30, 'prefix' => 'lease:'];

    protected function setUp(): void
    {
        parent::setUp();

        WorkerLease::reset();
        SnowflakeStrategy::reset();
        Carbon::setTestNow('2026-12-15 12:00:00');
    }

    protected function tearDown(): void
    {
        WorkerLease::reset();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * The defect this class exists for: one configured worker id read by many
     * processes. Each process leases its own, and a second never gets the
     * number the first holds.
     */
    public function testTwoProcessesLeaseDifferentWorkerIds(): void
    {
        $first = $this->lease(100)->workerId($this->options);

        // another process: its own statics, the same store
        WorkerLease::reset();
        $second = $this->lease(200)->workerId($this->options);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
        $this->assertTrue(Cache::store('array')->has('lease:' . $first));
        $this->assertTrue(Cache::store('array')->has('lease:' . $second));
    }

    public function testTheStoreIsNotAskedAgainBeforeHalfTheLease(): void
    {
        $lease = $this->lease(100);
        $workerId = $lease->workerId($this->options);

        Cache::store('array')->forget('lease:' . $workerId);
        Carbon::setTestNow(Carbon::now()->addSeconds(29));

        $this->assertSame($workerId, $lease->workerId($this->options));
        $this->assertFalse(Cache::store('array')->has('lease:' . $workerId), 'The store was asked before the lease was due.');
    }

    public function testALeaseIsRenewedAndOutlivesItsFirstTerm(): void
    {
        $lease = $this->lease(100);
        $workerId = $lease->workerId($this->options);

        Carbon::setTestNow(Carbon::now()->addSeconds(40));
        $this->assertSame($workerId, $lease->workerId($this->options));

        // past the first term, kept by the renewal
        Carbon::setTestNow(Carbon::now()->addSeconds(40));
        $this->assertTrue(Cache::store('array')->has('lease:' . $workerId));
    }

    /**
     * Idle past its lease, a process must not mint under a number somebody
     * else has taken meanwhile.
     */
    public function testALostLeaseIsNotUsedAndAnotherIsClaimed(): void
    {
        $lease = $this->lease(100);
        $workerId = $lease->workerId($this->options);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        Cache::store('array')->put('lease:' . $workerId, 'somebody else', 60);

        $again = $lease->workerId($this->options);

        $this->assertNotNull($again);
        $this->assertNotSame($workerId, $again);
        $this->assertSame('somebody else', Cache::store('array')->get('lease:' . $workerId));
    }

    /**
     * Too near the end of a lease to read and then write its key safely, a
     * process leaves the key alone and takes another number.
     */
    public function testALeaseNearItsEndIsGivenUpUntouched(): void
    {
        $lease = $this->lease(100);
        $workerId = $lease->workerId($this->options);
        $token = Cache::store('array')->get('lease:' . $workerId);

        Carbon::setTestNow(Carbon::now()->addSeconds(50));
        $again = $lease->workerId($this->options);

        $this->assertNotNull($again);
        $this->assertNotSame($workerId, $again);
        $this->assertSame($token, Cache::store('array')->get('lease:' . $workerId), 'The old key was written to.');
    }

    public function testARenewalTheStoreRefusesIsALostLease(): void
    {
        $store = new class() extends ArrayStore {
            public bool $refuse = false;

            public function put($key, $value, $seconds)
            {
                return $this->refuse ? false : parent::put($key, $value, $seconds);
            }
        };
        $lease = $this->lease(100, $this->factory(new CacheRepository($store)));
        $workerId = $lease->workerId($this->options);

        $store->refuse = true;
        Carbon::setTestNow(Carbon::now()->addSeconds(40));

        $this->assertNotSame($workerId, $lease->workerId($this->options));
    }

    public function testAForkedChildLeasesItsOwnAndLeavesTheParents(): void
    {
        $parent = $this->lease(100)->workerId($this->options);
        $child = $this->lease(101)->workerId($this->options);

        $this->assertNotSame($parent, $child);
        $this->assertTrue(Cache::store('array')->has('lease:' . $parent));
    }

    /**
     * Given back, a worker id is free a few seconds later, not at once: a
     * process claiming it in the same millisecond would mint the last id again.
     */
    public function testAReleasedLeaseFreesItsWorkerIdAfterAHold(): void
    {
        $lease = $this->lease(100);
        $workerId = $lease->workerId($this->options);

        $lease->release();
        $this->assertTrue(Cache::store('array')->has('lease:' . $workerId));

        Carbon::setTestNow(Carbon::now()->addSeconds(WorkerLease::RELEASE_HOLD + 1));
        $this->assertFalse(Cache::store('array')->has('lease:' . $workerId));
    }

    public function testAnotherProcessCannotReleaseTheLease(): void
    {
        $workerId = $this->lease(100)->workerId($this->options);

        $this->lease(200)->release();

        $this->assertTrue(Cache::store('array')->has('lease:' . $workerId));
    }

    public function testAnUnreachableStoreGivesNoLeaseAndIsLeftAloneForAWhile(): void
    {
        Log::spy();
        $asked = 0;
        $lease = $this->lease(100, $this->unreachable($asked));

        $this->assertNull($lease->workerId($this->options));
        $this->assertNull($lease->workerId($this->options));
        $this->assertSame(1, $asked, 'A failed store was asked again before the retry.');

        Carbon::setTestNow(Carbon::now()->addSeconds(31));
        $lease->workerId($this->options);

        $this->assertSame(2, $asked);
        Log::shouldHaveReceived('warning')->twice();
    }

    public function testNoLeaseWhenEveryWorkerIdIsTaken(): void
    {
        Log::spy();

        for ($workerId = 0; $workerId < WorkerLease::WORKER_IDS; $workerId++) {
            Cache::store('array')->put('lease:' . $workerId, 'taken', 60);
        }

        $this->assertNull($this->lease(100)->workerId($this->options));
        Log::shouldHaveReceived('warning')->once();
    }

    public function testSnowflakeMintsUnderTheLeasedWorkerId(): void
    {
        $id = (new SnowflakeStrategy())->generate(['worker_lease' => $this->options]);
        $workerId = $this->lease((int) getmypid())->workerId($this->options);

        $this->assertSame($workerId, ($id >> 12) & 0x3FF);
    }

    public function testAFixedWorkerIdIsPreferredToALease(): void
    {
        $id = (new SnowflakeStrategy())->generate(['worker_id' => 7, 'worker_lease' => $this->options]);

        $this->assertSame(7, ($id >> 12) & 0x3FF);
        $this->assertFalse(Cache::store('array')->has('lease:7'));
    }

    public function testSnowflakeStillMintsWhenTheStoreIsUnreachable(): void
    {
        Log::spy();
        $asked = 0;
        $this->app->instance(WorkerLease::class, $this->lease((int) getmypid(), $this->unreachable($asked)));

        $id = (new SnowflakeStrategy())->generate(['worker_lease' => $this->options]);

        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, $asked);
    }

    /**
     * A lease keeper that believes it runs in the given process.
     *
     * @param int $pid The process id it reports.
     * @param CacheFactory|null $cache Its cache stores; the application's when null.
     * @return WorkerLease
     */
    protected function lease(int $pid, ?CacheFactory $cache = null): WorkerLease
    {
        return new class($cache ?? $this->app->make(CacheFactory::class), $pid) extends WorkerLease {
            public function __construct(CacheFactory $cache, protected int $pid)
            {
                parent::__construct($cache);
            }

            protected function processId(): int
            {
                return $this->pid;
            }
        };
    }

    /**
     * Cache stores that are all the one given.
     *
     * @param Repository $repository The store.
     * @return CacheFactory
     */
    protected function factory(Repository $repository): CacheFactory
    {
        return new class($repository) implements CacheFactory {
            public function __construct(protected Repository $repository)
            {
            }

            public function store($name = null): Repository
            {
                return $this->repository;
            }
        };
    }

    /**
     * Cache stores that fail on every call, counting the calls.
     *
     * @param int $asked Incremented on every call.
     * @return CacheFactory
     */
    protected function unreachable(int &$asked): CacheFactory
    {
        return new class($asked) implements CacheFactory {
            public function __construct(protected int &$asked)
            {
            }

            public function store($name = null): Repository
            {
                $this->asked++;

                throw new RuntimeException('Connection refused');
            }
        };
    }
}
