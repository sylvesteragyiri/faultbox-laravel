<?php

namespace Faultbox\Laravel\Tests\Feature;

require_once __DIR__ . '/../Fixtures/OctaneEvents.php';

use Faultbox\Laravel\BreakdownMonitor;
use Faultbox\Laravel\Client;
use Faultbox\Laravel\RequestMonitor;
use Faultbox\Laravel\Support\RequestPool;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/** What a request or job spent its time on: BreakdownMonitor and the monitors around it. */
class BreakdownTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        foreach (['requests', 'queries', 'outgoing'] as $kind) {
            $app['config']->set("faultbox.$kind.enabled", true);
            $app['config']->set("faultbox.$kind.interval", 0); // send with every flush
        }
        $app['config']->set('faultbox.requests.sample_rate', 1);
        $app['config']->set('faultbox.requests.slow_ms', 60_000);
        $app->setBasePath(dirname(__DIR__, 2)); // so these tests are "the app"
    }

    private function configured(array $config = []): FakeTransport
    {
        foreach ($config as $key => $value) {
            $this->app['config']->set("faultbox.$key", $value);
        }
        $this->refreshClient();

        return $this->fake();
    }

    /** A query that took $ms, without running one. */
    public static function ran(string $sql, float $ms): void
    {
        event(new QueryExecuted($sql, ['hunter2'], $ms, DB::connection('testing')));
    }

    /** Waits by the clock: usleep() may return early on Windows. */
    public static function spend(int $ms): void
    {
        for ($until = hrtime(true) + $ms * 1_000_000; hrtime(true) < $until;) {
        }
    }

    private static function monitor(bool $queries = true, bool $calls = true): BreakdownMonitor
    {
        return new BreakdownMonitor($queries, $calls, true, dirname(__DIR__, 2));
    }

    public function test_an_example_request_says_what_it_spent_its_time_on(): void
    {
        $fake = $this->configured();
        Http::fake(function () {
            self::spend(15);

            return Http::response('ok');
        });
        Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
        $this->get('/invoices/42?token=s3cret');

        [$sample] = $fake->requestSamples();
        $this->assertSame('sampled', $sample['kind']);
        $breakdown = $sample['breakdown'];
        $this->assertSame(InvoiceController::class . '@show', $breakdown['action']);
        $this->assertSame([4, 21_000, 1], [$breakdown['queries'], $breakdown['query_us'], $breakdown['calls']]);
        $this->assertGreaterThanOrEqual(14_000, $breakdown['call_us']);

        [$lines, $invoice, $fast, $call] = $breakdown['parts'];
        $this->assertSame(['query', 'testing', 'select * from lines where invoice_id = ?', 2, 12_000],
            [$lines['kind'], $lines['connection'], $lines['sql'], $lines['times'], $lines['us']], 'the slowest first, repeats together');
        $this->assertMatchesRegularExpression('~^tests/Feature/BreakdownTest\.php:\d+$~', $lines['origin']);
        $this->assertSame(8_000, $invoice['us']);
        $this->assertArrayNotHasKey('origin', $fast, 'the line of a fast query is not worth looking up');
        $this->assertSame(['call', 'GET', 'api.example.com', '/v1/customers/*', 1, 0],
            [$call['kind'], $call['method'], $call['host'], $call['path'], $call['times'], $call['failed']]);
        $this->assertMatchesRegularExpression('~^tests/Feature/BreakdownTest\.php:\d+$~', $call['origin']);
        $starts = [$invoice['start_us'], $lines['start_us'], $fast['start_us'], $call['start_us']];
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts, 'in the order they ran, whatever took longest');
        $this->assertSame(0, $starts[0], 'counted from the first');

        $sent = json_encode($fake->telemetryBatches());
        foreach (['s3cret', 'hunter2', 'cus_9s6', '4242'] as $secret) {
            $this->assertStringNotContainsString($secret, $sent);
        }
    }

    public function test_a_request_does_not_get_what_the_one_before_it_did(): void
    {
        $fake = $this->configured();
        Route::get('/busy', function () {
            self::ran('select 1 from busy', 10);

            return 'ok';
        });
        Route::get('/idle', fn () => 'ok');
        $this->get('/busy');
        $this->get('/idle');

        [$busy, $idle] = $fake->requestSamples();
        $this->assertSame([1, 'Closure'], [$busy['breakdown']['queries'], $busy['breakdown']['action']]);
        $this->assertSame(['action' => 'Closure', 'queries' => 0, 'query_us' => 0, 'calls' => 0, 'call_us' => 0, 'parts' => []], $idle['breakdown']);
    }

    public function test_requests_that_are_not_examples_send_none(): void
    {
        $fake = $this->configured(['requests.sample_rate' => 0]);
        Route::get('/fast', fn () => 'ok');
        $this->get('/fast');
        $this->assertCount(1, $fake->requests());
        $this->assertSame([], $fake->requestSamples());
    }

    public function test_what_is_not_monitored_is_left_out_and_not_zero(): void
    {
        Route::get('/page', fn () => 'ok');

        $fake = $this->configured(['queries.enabled' => false]);
        $this->get('/page');
        $this->assertSame(['action', 'calls', 'call_us', 'parts'], array_keys($fake->requestSamples()[0]['breakdown']));

        $fake = $this->configured(['queries.enabled' => true, 'outgoing.enabled' => false]);
        $this->get('/page');
        $this->assertSame(['action', 'queries', 'query_us', 'parts'], array_keys($fake->requestSamples()[0]['breakdown']));

        $fake = $this->configured(['queries.enabled' => false]);
        $this->get('/page');
        $this->assertArrayNotHasKey('breakdown', $fake->requestSamples()[0], 'nothing to tell');
    }

    public function test_it_can_be_turned_off(): void
    {
        $fake = $this->configured(['breakdown.enabled' => false]);
        Route::get('/page', function () {
            self::ran('select 1 from a', 10);

            return 'ok';
        });
        $this->get('/page');
        $this->assertArrayNotHasKey('breakdown', $fake->requestSamples()[0]);
        $this->assertCount(1, $fake->queries(), 'the rest goes on');
    }

    public function test_a_slow_or_failed_job_run_says_what_it_spent_its_time_on(): void
    {
        $fake = $this->configured(['queue.job_runs.slow_ms' => 20, 'queries.slow_ms' => 5]);
        Http::fake(['*' => Http::response('', 503)]);
        $this->createJobsTable();
        foreach (['fast', 'slow', 'fails', 'times out'] as $how) {
            BusyJob::dispatch($how)->onConnection('database');
        }
        for ($i = 0; $i < 4; $i++) {
            rescue(fn () => $this->work(), report: false);
        }
        event(new WorkerStopping(0));

        $runs = array_merge(...array_map(static fn (array $b) => $b['jobs'] ?? [], $fake->telemetryBatches()));
        $this->assertSame(['succeeded', 'succeeded', 'failed', 'timed_out'], array_column($runs, 'outcome'));
        [$fast, $slow, $failed, $timedOut] = $runs;
        $this->assertArrayNotHasKey('breakdown', $fast);
        $this->assertArrayNotHasKey('action', $slow['breakdown'], 'the job class says it');
        $this->assertContains('select * from reports where id = ?', array_column($slow['breakdown']['parts'], 'sql'));
        $this->assertSame([1, 1], [$failed['breakdown']['calls'], array_column($failed['breakdown']['parts'], 'failed', 'kind')['call']]);
        $this->assertGreaterThanOrEqual(25_000, $timedOut['breakdown']['call_us'], 'the call it was still waiting for counts');

        // Its slow queries and failed calls carry the run's ID, not that of the request that dispatched it.
        $this->assertContains($slow['id'], array_column($fake->querySamples(), 'correlation_id'));
        $this->assertContains($failed['id'], array_column($fake->outgoingSamples(), 'correlation_id'));
        $this->assertStringStartsWith('tests/Feature/BreakdownTest.php:', $fake->outgoingSamples()[0]['origin']);
    }

    public function test_only_a_few_runs_of_a_job_get_one(): void
    {
        $fake = $this->configured(['queue.job_runs.slow_ms' => 0]);
        $this->createJobsTable();
        for ($i = 0; $i < 8; $i++) {
            BusyJob::dispatch('fast')->onConnection('database');
            $this->work();
        }
        event(new WorkerStopping(0));
        $runs = array_merge(...array_map(static fn (array $b) => $b['jobs'] ?? [], $fake->telemetryBatches()));
        $this->assertCount(8, $runs);
        $this->assertCount(5, array_filter($runs, static fn (array $run) => isset($run['breakdown'])));
    }

    public function test_calls_at_the_same_time_count_once(): void
    {
        $monitor = self::monitor(queries: false);
        $second = 1_000_000_000;
        foreach ([[10, 2000], [11, 2000], [10, 500], [20, 1000]] as [$start, $ms]) {
            $monitor->call(new \stdClass(), $start * $second, $ms, 'GET', 'api.example.com', '/', null, false);
        }
        $breakdown = $monitor->request();
        $this->assertSame([4, 4_000_000], [$breakdown['calls'], $breakdown['call_us']], '10 to 13, and 20 to 21');
        $this->assertSame(5_500_000, $breakdown['parts'][0]['us'], 'each call has its own time');

        // Many calls are put together on the way, with the same result.
        $monitor->reset();
        for ($i = 0; $i < 1000; $i++) {
            $monitor->call(new \stdClass(), $second + $i * 10_000_000, 15, 'GET', 'api.example.com', '/', null, false);
        }
        $this->assertSame(10_005_000, $monitor->request()['call_us']);
    }

    public function test_repeats_count_from_the_first_start(): void
    {
        $monitor = self::monitor();
        $now = (int) hrtime(true);
        // In a pool, the call that started first can end last.
        $monitor->call(new \stdClass(), $now - 80_000_000, 10, 'GET', 'a.example.com', '/', null, false);
        $monitor->call(new \stdClass(), $now - 100_000_000, 60, 'GET', 'a.example.com', '/', null, true);
        $monitor->call(new \stdClass(), $now - 90_000_000, 5, 'GET', 'b.example.com', '/', null, false);
        $monitor->query('mysql', 'select 1', 20_000);
        $monitor->query('mysql', 'select 1', 1);
        [$query, $a, $b] = $monitor->request()['parts'];
        $this->assertSame([0, 1, 10_000], [$a['start_us'], $a['failed'], $b['start_us']]);
        $this->assertGreaterThanOrEqual(80_000, $query['start_us'], 'when it began, not when it was reported');
        $this->assertLessThan(100_000, $query['start_us']);
    }

    public function test_the_size_is_limited(): void
    {
        $monitor = self::monitor();
        for ($i = 0; $i < 1000; $i++) {
            $monitor->query('mysql', "select $i from " . str_repeat('é', 2000), $i);
            $monitor->call(new \stdClass(), $i, 1, 'GET', "h$i.example.com", '/', null, false);
        }
        $breakdown = $monitor->request();
        $this->assertSame([1000, 499_500, 1000], [$breakdown['queries'], $breakdown['query_us'], $breakdown['calls']], 'everything is in the totals');
        $this->assertCount(10, $breakdown['parts']);
        $this->assertLessThanOrEqual(1000, strlen($breakdown['parts'][0]['sql']));
        $this->assertStringEndsWith('…', $breakdown['parts'][0]['sql']);
        $this->assertTrue(mb_check_encoding($breakdown['parts'][0]['sql'], 'UTF-8'));
    }

    public function test_a_failing_app_does_not_fill_the_pool(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fbx');
        try {
            $pool = new RequestPool($path, 60);
            $note = [1000.0, 'GET', '/broken', 500, 5, 'failed', 'id', ['action' => str_repeat('A', 2000), 'parts' => []]];
            for ($i = 0; $i < 1000; $i++) {
                $this->assertSame([], $pool->add([$note], 1000.0));
            }
            $this->assertLessThan(700 << 10, filesize($path));
            [$routes, , $samples] = RequestMonitor::items($pool->add([$note], 1061.0), 1061.0);
            $this->assertSame(1001, $routes[0]['server_error'], 'every request is counted');
            $this->assertArrayHasKey('breakdown', $samples[0]);
        } finally {
            @unlink($path);
        }
    }

    public function test_batches_stay_below_the_servers_limit(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fbx');
        try {
            $fake = $this->configured(['requests.interval' => 60, 'requests.pool_path' => $path, 'queries.enabled' => true]);
            $now = 1_797_243_440.0;
            $this->app->make(Client::class)->setClock(static function () use (&$now): float {
                return $now;
            });
            for ($i = 0; $i < 50; $i++) {
                Route::get("/page$i", function () {
                    foreach (['a', 'b', 'c', 'd', 'e'] as $table) {
                        self::ran("select * from $table where " . str_repeat('x', 1500), 10);
                    }

                    return 'ok';
                });
                $this->get("/page$i");
            }
            $this->assertSame([], $fake->requestSamples(), 'they wait in the pool');
            $now += 61;
            $this->get('/page0');

            $samples = $fake->requestSamples();
            $this->assertCount(50, $samples);
            $this->assertGreaterThan(240 << 10, strlen(json_encode($samples)), 'too much for one batch, with the rest');
            foreach ($fake->telemetryBatches() as $batch) {
                $this->assertLessThan(200 << 10, strlen(json_encode($batch)));
            }
        } finally {
            @unlink($path);
        }
    }
}

class InvoiceController
{
    public function show(string $id): string
    {
        BreakdownTest::ran("select * from invoices where id = $id", 8);
        foreach ([1, 2] as $line) {
            BreakdownTest::ran('select * from lines where invoice_id = 4242', 6);
        }
        BreakdownTest::ran('select count(*) from users', 1);
        Http::get('https://api.example.com/v1/customers/cus_9s6?key=s3cret');

        return 'ok';
    }
}

class BusyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $how)
    {
    }

    public function handle(): void
    {
        match ($this->how) {
            'slow' => $this->slow(),
            'fails' => $this->fails(),
            'times out' => $this->timesOut(),
            default => null,
        };
    }

    private function slow(): void
    {
        BreakdownTest::ran('select * from reports where id = 7', 12);
        BreakdownTest::spend(30);
    }

    private function fails(): void
    {
        Http::get('https://api.example.com/v1/reports');
        throw new \RuntimeException('No answer');
    }

    /** As the worker's alarm would, in the middle of a call. */
    private function timesOut(): void
    {
        Http::fake(function () {
            BreakdownTest::spend(30);
            event(new JobTimedOut('database', $this->job, 1));

            return Http::response('late');
        });
        Http::get('https://slow.example.com/');
    }
}
