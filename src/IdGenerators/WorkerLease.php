<?php

namespace Allnetru\Sharding\IdGenerators;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Lease a Snowflake worker id to this process through a cache store.
 *
 * A worker id keeps ids apart only while no two processes hold the same one,
 * and a fixed `worker_id` cannot promise that: one value in the environment is
 * read by every process of a container — web workers, queue workers, scheduled
 * commands — and each keeps its own sequence counter. A lease hands each live
 * process a number of its own instead, from any store with an atomic `add()`:
 * Redis, Memcached, the database or DynamoDB.
 *
 * The lease is the process's, kept in static properties as the strategy's
 * sequence counter is: an instance would not outlive a request under Octane,
 * which resolves services on a fresh copy of the application each time.
 *
 * The number is claimed on the first id and kept for `ttl` seconds, so the
 * store is asked once per process and then once per half a lease, never per id.
 * No cache contract compares and sets, so a lease is renewed — read, then
 * written — only by an id minted between half and three quarters of its term:
 * a quarter of it is then still left, and the key cannot run out between the
 * read and the write unless the process stalls that long in between. Later
 * than that the process does not touch the key at all: it lets it run out and
 * claims another number before it mints, so an id is never minted under a
 * number somebody else may hold by then. A write the store refuses is a lost
 * lease too. A forked child notices the process id changed and claims its own
 * instead of sharing its parent's. The number is given back when the process
 * ends, by the same rule, and stays taken a few seconds more: a process that
 * claimed it at once could otherwise mint in the same millisecond, from the
 * same sequence, the id this one minted last.
 *
 * When the store cannot be reached, or every number is taken, no lease is
 * returned and the strategy falls back to the host derived id; the failure is
 * logged once and the store is not asked again for `retry` seconds.
 */
class WorkerLease
{
    /**
     * Snowflake worker ids available to lease.
     */
    public const WORKER_IDS = 1024;

    /**
     * Default lease length in seconds.
     */
    public const DEFAULT_TTL = 600;

    /**
     * Default seconds before a store that failed is asked again.
     */
    public const DEFAULT_RETRY = 30;

    /**
     * Seconds a given back worker id stays taken, so the next process to claim it
     * mints in a later millisecond than this one did, by a margin for clocks of
     * different machines.
     */
    public const RELEASE_HOLD = 5;

    /**
     * Default prefix of the lease keys, followed by the worker id.
     */
    public const DEFAULT_PREFIX = 'sharding:snowflake:worker:';

    /**
     * The worker id held, or null when none is.
     */
    protected static ?int $workerId = null;

    /**
     * What this process writes under the key, so it renews and frees only its own.
     */
    protected static ?string $token = null;

    /**
     * The process the lease was claimed by.
     */
    protected static ?int $owner = null;

    /**
     * When the lease is renewed by the next id, as a Unix time in seconds.
     */
    protected static float $renewAt = 0.0;

    /**
     * When the lease runs out in the store, as this process last wrote it.
     */
    protected static float $expiresAt = 0.0;

    /**
     * Until when a failed store is not asked again, as a Unix time in seconds.
     */
    protected static float $retryAt = 0.0;

    /**
     * The store the lease is kept in, to give it back on shutdown.
     */
    protected static ?string $store = null;

    /**
     * The key the lease is kept under.
     */
    protected static ?string $key = null;

    /**
     * Whether giving the lease back on shutdown is already arranged.
     */
    protected static bool $releasing = false;

    /**
     * Create a lease keeper.
     *
     * @param CacheFactory $cache The application's cache stores.
     * @return void
     */
    public function __construct(protected CacheFactory $cache)
    {
    }

    /**
     * The worker id this process holds, claimed or renewed as needed.
     *
     * @param array{store?: string|null, ttl?: int|string|null, retry?: int|string|null, prefix?: string|null} $options
     * @return int|null Null when no lease could be had.
     */
    public function workerId(array $options): ?int
    {
        $now = $this->now();

        if (static::$owner !== null && static::$owner !== $this->processId()) {
            // a forked child: the parent's lease stays the parent's
            $this->forget();
        }

        if (static::$workerId !== null && $now < static::$renewAt) {
            return static::$workerId;
        }

        if ($now < static::$retryAt) {
            return null;
        }

        $ttl = max(2, (int) ($options['ttl'] ?? self::DEFAULT_TTL));
        $prefix = (string) ($options['prefix'] ?? self::DEFAULT_PREFIX);

        try {
            $store = $this->cache->store($options['store'] ?? null);

            if (static::$workerId === null || !$this->renew($store, $ttl, $now)) {
                $this->claim($store, $prefix, $ttl);
                static::$store = $options['store'] ?? null;
            }
        } catch (Throwable $exception) {
            $this->forget();
            static::$retryAt = $now + max(1, (int) ($options['retry'] ?? self::DEFAULT_RETRY));

            Log::warning('Snowflake worker id lease unavailable, falling back to a host derived id', [
                'store' => $options['store'] ?? null,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        static::$renewAt = $now + $ttl / 2;
        static::$expiresAt = $now + $ttl;

        return static::$workerId;
    }

    /**
     * Give the lease back, if this process still holds it.
     *
     * @return void
     */
    public function release(): void
    {
        if (static::$key === null || static::$owner !== $this->processId()) {
            return;
        }

        // too close to running out to read and then delete safely: it runs out by itself
        if (!$this->safeToTouch($this->now())) {
            $this->forget();

            return;
        }

        try {
            $store = $this->cache->store(static::$store);

            if ($store->get(static::$key) === static::$token) {
                $store->put(static::$key, static::$token, self::RELEASE_HOLD);
            }
        } catch (Throwable) {
            // the lease runs out by itself
        }

        $this->forget();
    }

    /**
     * Forget the lease without giving it back, and any failure remembered.
     *
     * Intended for tests: a process has no reason to drop a lease it holds.
     *
     * @return void
     */
    public static function reset(): void
    {
        static::$workerId = null;
        static::$token = null;
        static::$owner = null;
        static::$store = null;
        static::$key = null;
        static::$renewAt = 0.0;
        static::$expiresAt = 0.0;
        static::$retryAt = 0.0;
    }

    /**
     * Extend the lease held, if it is still this process's and a quarter of it is left.
     *
     * @param Repository $store Where the lease is kept.
     * @param int $ttl Lease length in seconds.
     * @param float $now The current time in seconds.
     * @return bool False when the lease was given up or lost.
     */
    protected function renew(Repository $store, int $ttl, float $now): bool
    {
        if (
            static::$key === null
            || !$this->safeToTouch($now)
            || $store->get(static::$key) !== static::$token
            || !$store->put(static::$key, static::$token, $ttl)
        ) {
            $this->forget();

            return false;
        }

        return true;
    }

    /**
     * Whether a quarter of the lease is still left, so its key may be read and then written.
     *
     * @param float $now The current time in seconds.
     * @return bool
     */
    protected function safeToTouch(float $now): bool
    {
        return $now < static::$expiresAt - (static::$expiresAt - static::$renewAt) / 2;
    }

    /**
     * Take the first free worker id, starting from a random one so processes
     * starting together do not all try the same numbers in turn.
     *
     * @param Repository $store Where the lease is kept.
     * @param string $prefix Prefix of the lease keys.
     * @param int $ttl Lease length in seconds.
     * @return void
     *
     * @throws RuntimeException When every worker id is leased.
     */
    protected function claim(Repository $store, string $prefix, int $ttl): void
    {
        $token = Str::random(32);
        $start = random_int(0, self::WORKER_IDS - 1);

        for ($step = 0; $step < self::WORKER_IDS; $step++) {
            $workerId = ($start + $step) % self::WORKER_IDS;

            if ($store->add($prefix . $workerId, $token, $ttl)) {
                static::$workerId = $workerId;
                static::$token = $token;
                static::$owner = $this->processId();
                static::$key = $prefix . $workerId;
                $this->giveBackOnShutdown();

                return;
            }
        }

        throw new RuntimeException('Every Snowflake worker id is leased.');
    }

    /**
     * Drop what this process knows of a lease, without touching the store.
     *
     * @return void
     */
    protected function forget(): void
    {
        static::$workerId = null;
        static::$token = null;
        static::$owner = null;
        static::$store = null;
        static::$key = null;
        static::$renewAt = 0.0;
        static::$expiresAt = 0.0;
    }

    /**
     * Arrange once for the lease to be given back when the process ends.
     *
     * @return void
     */
    protected function giveBackOnShutdown(): void
    {
        if (static::$releasing) {
            return;
        }

        static::$releasing = true;
        register_shutdown_function(fn () => $this->release());
    }

    /**
     * The current time in seconds.
     *
     * @return float
     */
    protected function now(): float
    {
        return Carbon::now()->getPreciseTimestamp(3) / 1000;
    }

    /**
     * The current process id.
     *
     * @return int
     */
    protected function processId(): int
    {
        return (int) getmypid();
    }
}
