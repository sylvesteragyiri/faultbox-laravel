<?php

namespace Faultbox\Laravel\Tests\Feature;

require_once __DIR__ . '/../Fixtures/FakeRedis.php';

use Faultbox\Laravel\Client;
use Faultbox\Laravel\Tests\Fixtures\FakeRedis;
use Faultbox\Laravel\Tests\Fixtures\SucceedingJob;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;

class QueueSizesTest extends TestCase
{
    private FakeTransport $fake;

    private FakeRedis $redis;

    private int $now;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.connections.redis', ['driver' => 'fake-redis', 'queue' => 'default']);
        $app['config']->set('queue.connections.redis-long', ['driver' => 'fake-redis', 'queue' => 'long']);
        $app['config']->set('queue.connections.fallback', ['driver' => 'failover', 'connections' => ['redis', 'sync', 'database']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createJobsTable();
        $this->now = time();
        $this->redis = $redis = new FakeRedis();
        $this->app->make('queue')->addConnector('fake-redis', fn () => new class($redis) implements ConnectorInterface {
            public function __construct(private FakeRedis $redis)
            {
            }

            public function connect(array $config): QueueContract
            {
                return new RedisQueue($this->redis, $config['queue']);
            }
        });
        $this->start();
    }

    private function start(array $config = []): Client
    {
        $this->app['config']->set($config);
        $client = $this->refreshClient();
        $client->setClock(fn (): float => (float) $this->now);
        $this->fake = $client->fake();

        return $client;
    }

    /** What the next minute's flush sends, by "connection:queue". */
    private function report(): array
    {
        $this->fake->reset();
        $this->artisan('faultbox:flush')->assertSuccessful();
        $sizes = [];
        foreach ($this->fake->queueSizes() as $item) {
            $sizes[$item['connection'] . ':' . $item['queue']] = $item;
        }

        return $sizes;
    }

    private function insertJob(int $available, ?int $reserved = null, string $queue = 'default'): void
    {
        DB::table('jobs')->insert([
            'queue' => $queue, 'payload' => '{"secret":"s3cret"}', 'attempts' => 0,
            'reserved_at' => $reserved, 'available_at' => $available, 'created_at' => $this->now - 9000,
        ]);
    }

    public function test_it_reports_the_default_queue_without_its_payloads(): void
    {
        $this->insertJob($this->now - 90);
        $this->insertJob($this->now - 30);
        $this->insertJob($this->now + 600);
        $this->insertJob($this->now - 500, $this->now - 5);

        $sizes = $this->report();
        $this->assertSame(['database:default'], array_keys($sizes));
        $item = $sizes['database:default'];
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $item['timestamp']);
        unset($item['timestamp']);
        $this->assertEqualsWithDelta(90_000, $item['oldest_wait_ms'], 2_000);
        unset($item['oldest_wait_ms']);
        $this->assertSame(['connection' => 'database', 'queue' => 'default', 'pending' => 2, 'delayed' => 1, 'reserved' => 1], $item);
        $this->assertStringNotContainsString('s3cret', json_encode($this->fake->sent()));
    }

    public function test_an_empty_queue_has_no_oldest_job(): void
    {
        $item = $this->report()['database:default'];
        $this->assertSame(0, $item['pending']);
        $this->assertArrayNotHasKey('oldest_wait_ms', $item);
    }

    public function test_queues_come_from_the_config_and_from_workers(): void
    {
        $client = $this->start(['faultbox.queue.sizes.queues' => 'mail, redis-long:long,no-such-connection:x,has space,']);
        $this->assertNull(event(new Looping('redis', 'default,webhooks'), [], true), 'a listener that answers would pause the worker');
        $this->assertSame(
            ['database:mail', 'redis-long:long', 'database:no-such-connection:x', 'database:default', 'redis:default', 'redis:webhooks'],
            array_keys($this->report()),
        );

        $this->now += 8 * 86_400;
        $this->assertArrayNotHasKey('redis:webhooks', $this->report(), 'no worker has listened to it for a week');
        $client->queueSizes()->looping('redis', 'webhooks');
        $this->assertArrayHasKey('redis:webhooks', $this->report());
    }

    public function test_a_worker_writes_its_queues_once_an_hour(): void
    {
        $writes = 0;
        $this->app['cache']->extend('counting', function () use (&$writes) {
            return $this->app['cache']->repository(new class($writes) extends \Illuminate\Cache\ArrayStore {
                public function __construct(private int &$writes)
                {
                    parent::__construct();
                }

                public function put($key, $value, $seconds)
                {
                    $this->writes++;

                    return parent::put($key, $value, $seconds);
                }
            });
        });
        $this->app['config']->set('cache.stores.counting', ['driver' => 'counting']);
        $this->start(['faultbox.queue.sizes.store' => 'counting']);
        for ($i = 0; $i < 3500; $i += 10) {
            event(new Looping('redis', 'default'));
            $this->now += 10;
        }
        $this->assertSame(1, $writes);
        $this->now += 400;
        event(new Looping('redis', 'default'));
        $this->assertSame(2, $writes);
    }

    public function test_a_failover_connection_reports_the_ones_behind_it(): void
    {
        $this->start(['queue.default' => 'fallback']);
        $this->assertSame(['redis:default', 'database:default'], array_keys($this->report()));
    }

    public function test_redis_counts_due_jobs_that_no_worker_has_moved_to_the_list(): void
    {
        $this->start(['queue.default' => 'redis']);
        $this->redis->sets['queues:default:delayed'] = ['a' => $this->now - 300, 'b' => $this->now - 10, 'c' => $this->now + 60];
        $this->redis->sets['queues:default:reserved'] = ['d' => $this->now + 90];

        $item = $this->report()['redis:default'];
        $this->assertSame([2, 1, 1, 300_000], [$item['pending'], $item['delayed'], $item['reserved'], $item['oldest_wait_ms']]);
    }

    public function test_a_delay_is_not_part_of_the_wait(): void
    {
        $this->start(['queue.default' => 'redis']);
        $this->redis->push('default', ['uuid' => 'a', 'attempts' => 0, 'createdAt' => $this->now - 3600, 'delay' => 3580]);
        $this->assertSame(20_000, $this->report()['redis:default']['oldest_wait_ms']);
    }

    public function test_a_retry_counts_from_when_it_was_first_seen_waiting(): void
    {
        $this->start(['queue.default' => 'redis']);
        $this->redis->push('default', ['uuid' => 'a', 'attempts' => 2, 'createdAt' => $this->now - 86_400]);
        $this->assertSame(0, $this->report()['redis:default']['oldest_wait_ms']);
        $this->now += 60;
        $this->assertSame(60_000, $this->report()['redis:default']['oldest_wait_ms']);

        // A job behind it came later, so the retry has waited at least as long.
        $this->redis->push('default', ['uuid' => 'b', 'attempts' => 0, 'createdAt' => $this->now - 400]);
        $this->assertSame(400_000, $this->report()['redis:default']['oldest_wait_ms']);

        // The next attempt is a new wait.
        $this->redis->lists['queues:default'] = [];
        $this->redis->push('default', ['uuid' => 'a', 'attempts' => 3, 'createdAt' => $this->now - 86_400]);
        $this->assertSame(0, $this->report()['redis:default']['oldest_wait_ms']);
    }

    public function test_nothing_waits_longer_than_since_the_queue_was_empty(): void
    {
        $this->start(['queue.default' => 'redis']);
        $this->report();
        $this->now += 60;
        // queue:retry puts a failed job back with its first dispatch time and no attempts.
        $this->redis->push('default', ['uuid' => 'a', 'attempts' => 0, 'createdAt' => $this->now - 86_400]);
        $this->assertSame(60_000, $this->report()['redis:default']['oldest_wait_ms']);
        $this->now += 60;
        $this->assertSame(120_000, $this->report()['redis:default']['oldest_wait_ms']);
    }

    public function test_a_real_redis_queue_when_available(): void
    {
        if (! getenv('REDIS_HOST') || ! extension_loaded('redis')) {
            $this->markTestSkipped('Set REDIS_HOST to run the Redis driver test.');
        }
        $name = 'faultbox-sizes-test-' . getmypid();
        $this->start([
            'database.redis.client' => 'phpredis',
            'database.redis.default' => ['host' => getenv('REDIS_HOST'), 'port' => (int) (getenv('REDIS_PORT') ?: 6379), 'database' => 15],
            'queue.connections.real' => ['driver' => 'redis', 'connection' => 'default', 'queue' => $name, 'retry_after' => 90],
            'queue.default' => 'real',
        ]);
        $this->travelTo(now()->startOfSecond());
        try {
            $this->now = now()->getTimestamp();
            SucceedingJob::dispatch();
            SucceedingJob::dispatch()->delay(10);
            SucceedingJob::dispatch()->delay(600);
            $item = $this->report()["real:$name"];
            $this->assertSame([1, 2, 0, 0], [$item['pending'], $item['delayed'], $item['reserved'], $item['oldest_wait_ms']]);

            // No worker: the first delayed job is due but still in the delayed set.
            $this->app['redis']->connection()->lpop("queues:$name");
            $this->travel(70)->seconds();
            $this->now += 70;
            $item = $this->report()["real:$name"];
            $this->assertSame([1, 1, 60_000], [$item['pending'], $item['delayed'], $item['oldest_wait_ms']]);
        } finally {
            foreach (['', ':notify', ':delayed', ':reserved'] as $part) {
                $this->app['redis']->connection()->del("queues:$name$part");
            }
        }
    }

    public function test_a_queue_that_cannot_be_asked_is_left_out(): void
    {
        $this->start(['faultbox.queue.sizes.queues' => ['redis:default']]);
        $this->redis->down = true;
        $this->assertSame(['database:default'], array_keys($this->report()));
    }

    public function test_a_broken_cache_store_still_reports_the_known_queues(): void
    {
        $this->start(['faultbox.queue.sizes.store' => 'no-such-store']);
        $this->assertSame(['database:default'], array_keys($this->report()));
        event(new Looping('redis', 'default')); // and never breaks the worker
    }

    public function test_an_outage_does_not_fail_the_scheduled_task(): void
    {
        $this->fake = $this->app->make(Client::class)->fake(503);
        $this->artisan('faultbox:flush')->assertSuccessful();
    }

    public function test_it_can_be_turned_off(): void
    {
        foreach (['faultbox.queue.sizes.enabled', 'faultbox.queue.enabled'] as $setting) {
            $client = $this->start([$setting => false]);
            $this->assertSame([], $this->report());
            $this->assertNull($client->queueSizes());
            $this->assertNull($client->reportQueueSizes());
            $this->app['config']->set($setting, true);
        }
    }

    public function test_the_flush_is_scheduled_when_jobs_can_wait(): void
    {
        $this->assertSame(1, $this->scheduledFlushes(['queue.default' => 'database']));
        $this->assertSame(0, $this->scheduledFlushes(['queue.default' => 'sync']));
        $this->assertSame(1, $this->scheduledFlushes(['queue.default' => 'sync', 'faultbox.queue.sizes.queues' => ['redis:default']]));
        $this->assertSame(0, $this->scheduledFlushes(['queue.default' => 'database', 'faultbox.queue.sizes.enabled' => false]));
    }

    private function scheduledFlushes(array $config): int
    {
        $this->app['config']->set(['faultbox.octane.enabled' => false, 'faultbox.queue.sizes.queues' => [], ...$config]);
        $this->refreshClient();
        $this->app->forgetInstance(Schedule::class);

        return count(array_filter($this->app->make(Schedule::class)->events(), fn ($e) => str_contains((string) $e->command, 'faultbox:flush')));
    }
}
