<?php

namespace Faultbox\Laravel\Tests\Feature;

require_once __DIR__ . '/../Fixtures/OctaneEvents.php';

use Faultbox\Laravel\Client;
use Faultbox\Laravel\QueryMonitor;
use Faultbox\Laravel\Support\QueryPool;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Laravel\Octane\Events as Octane;

class QueryMonitorTest extends TestCase
{
    use WithConsoleEvents;

    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'fbx');
        unlink($this->path);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->path);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('faultbox.queries.enabled', true);
        $app['config']->set('faultbox.queries.interval', 0); // send with every flush, except in the pooling tests
        $app['config']->set('faultbox.queries.pool_path', $this->path);
        $app['config']->set('faultbox.queries.slow_ms', 60_000);
    }

    private function configured(array $config): FakeTransport
    {
        foreach ($config as $key => $value) {
            $this->app['config']->set("faultbox.$key", $value);
        }
        $this->refreshClient();

        return $this->fake();
    }

    private function monitor(): QueryMonitor
    {
        return $this->app->make(Client::class)->queries();
    }

    /** A query that took $ms, without running one. */
    private function ran(string $sql, float $ms = 1, string $connection = 'testing', ?QueryMonitor $on = null): void
    {
        $event = new QueryExecuted($sql, ['hunter2'], $ms, DB::connection('testing'));
        $event->connectionName = $connection;
        ($on ?? $this->monitor())->record($event);
    }

    /** @return array<string, array> by statement */
    private static function bySql(array $items): array
    {
        return array_column($items, null, 'sql');
    }

    /** A monitor of its own, with a clock and settings to choose. */
    private function make(float &$now, bool $console = true, string $basePath = '/app', int $slowMs = 100): QueryMonitor
    {
        return new QueryMonitor($slowMs, 3, QueryMonitor::DEFAULT_IGNORE, ['/up'], ['queue:*'], $console, $basePath, static function () use (&$now) {
            return $now;
        }, static fn () => 'req-1');
    }

    private static function items(QueryMonitor $monitor, float $now): array
    {
        [$shapes, $notes] = $monitor->drain(true);

        return QueryMonitor::items((new QueryPool('', 0))->add($shapes, $notes, $now), $now);
    }

    public function test_a_requests_queries_are_totalled_without_their_values(): void
    {
        Route::get('/users/{id}', function (string $id) {
            DB::select('select ? as a', [$id]);
            DB::select('select ? as a', ['hunter2']);

            return DB::select("select 'hunter2' as b, 42 as c");
        });
        $fake = $this->fake();
        $this->get('/users/7?token=hunter2')->assertOk();
        $this->get('/users/8')->assertOk();

        $queries = $fake->queries();
        $this->assertSame(['select ? as a', 'select ? as b, ? as c', 'select ? as a', 'select ? as b, ? as c'], array_column($queries, 'sql'));
        $this->assertSame('testing', $queries[0]['connection']);
        $this->assertSame(2, $queries[0]['count']);
        $this->assertSame(2, array_sum($queries[0]['buckets']));
        $this->assertGreaterThanOrEqual($queries[0]['max_us'], $queries[0]['total_us']);
        $this->assertSame(0, $queries[0]['repeated']);
        $this->assertStringEndsWith(':00:00.000Z', $queries[0]['timestamp']);

        $this->assertSame([3, 3], array_column($fake->queryMinutes(), 'count'));
        $source = $fake->querySources()[0];
        $this->assertSame(['request', 'GET /users/{id}', 1, 3, 3], [$source['kind'], $source['name'], $source['runs'], $source['queries'], $source['max_queries']]);
        $this->assertSame([], $fake->querySamples());
        $this->assertStringNotContainsString('hunter2', json_encode($fake->sent()));
    }

    public function test_repeated_queries_are_noticed(): void
    {
        Route::get('/orders', function () {
            for ($i = 0; $i < 12; $i++) {
                DB::select('select ? as customer', [$i]);
                DB::select('select 1 as a limit 500 offset ' . $i * 500); // chunk()
            }
            for ($i = 0; $i < 9; $i++) {
                DB::select('select ? as few', [$i]);
            }
        });
        $fake = $this->fake();
        $this->withHeader('X-Request-ID', 'req-42')->get('/orders')->assertOk();

        $queries = self::bySql($fake->queries());
        $this->assertSame([1, 12], [$queries['select ? as customer']['repeated'], $queries['select ? as customer']['max_repeats']]);
        $this->assertSame(0, $queries['select ? as few']['repeated']);
        $this->assertSame(0, $queries['select ? as a limit ? offset ?']['repeated']);

        $this->assertCount(1, $fake->querySamples());
        $sample = $fake->querySamples()[0];
        $this->assertSame(['repeated', 'select ? as customer', 12, 'request', 'GET /orders'], [$sample['kind'], $sample['sql'], $sample['times'], $sample['source_kind'], $sample['source']]);
        $this->assertSame($queries['select ? as customer']['total_us'], $sample['duration_us']);
        $this->assertSame('req-42', $sample['correlation_id']);
    }

    public function test_slow_queries_are_kept_with_where_they_came_from(): void
    {
        $now = 1_800_000_000.0;
        $monitor = $this->make($now, basePath: dirname(__DIR__, 2));
        $monitor->jobStarting($job = new \stdClass(), 'App\Jobs\Sync');
        $this->ran('select fast', 99.9, on: $monitor);
        $this->ran('select slow', 100, on: $monitor);
        $this->assertTrue($monitor->ended($job));
        [$queries, , , $samples] = self::items($monitor, $now);

        $this->assertSame([1, 0], [self::bySql($queries)['select fast']['buckets'][7], self::bySql($queries)['select slow']['buckets'][8]]);
        $this->assertCount(1, $samples);
        $this->assertSame([100_000, 1, 'job', 'App\Jobs\Sync'], [$samples[0]['duration_us'], $samples[0]['times'], $samples[0]['source_kind'], $samples[0]['source']]);
        $this->assertMatchesRegularExpression('~^tests/Feature/QueryMonitorTest\.php:\d+$~', $samples[0]['origin']);
    }

    public function test_a_query_in_a_view_points_at_the_blade_file(): void
    {
        $views = sys_get_temp_dir() . '/fbx-views-' . bin2hex(random_bytes(4));
        mkdir($views . '/resources', recursive: true);
        file_put_contents($views . '/resources/orders.blade.php', '@php($run()) done');
        try {
            $now = 1_800_000_000.0;
            $monitor = $this->make($now, basePath: $views);
            View::addLocation($views . '/resources');
            $monitor->jobStarting($job = new \stdClass(), 'Report');
            $html = View::make('orders', ['run' => fn () => $this->ran('select slow', 500, on: $monitor)])->render();
            $monitor->ended($job);
            $this->assertStringContainsString('done', $html);
            $this->assertSame('resources/orders.blade.php', self::items($monitor, $now)[3][0]['origin'] ?? null);
        } finally {
            unlink($views . '/resources/orders.blade.php');
            rmdir($views . '/resources');
            rmdir($views);
        }
    }

    public function test_ignored_statements_routes_and_dry_runs_are_not_counted(): void
    {
        Route::get('/up', fn () => DB::select('select 1 as up'));
        Route::get('/page', function () {
            DB::statement('create table if not exists "telescope_entries" (id integer)');
            DB::select('select * from "telescope_entries"');
            DB::pretend(fn () => DB::select('select 1 as pretended'));
            DB::select('select 1 as counted');
        });
        $fake = $this->fake();
        $this->get('/up')->assertOk();
        $this->get('/page')->assertOk();
        $this->assertSame(['select ? as counted'], array_column($fake->queries(), 'sql'));
        $this->assertSame(['GET /page'], array_column($fake->querySources(), 'name'));

        $fake = $this->configured(['queries.ignore' => ['*counted*'], 'requests.ignore' => []]);
        $this->get('/page')->assertOk();
        $this->assertNotContains('select ? as counted', array_column($fake->queries(), 'sql'));
    }

    public function test_it_can_be_turned_off(): void
    {
        Route::get('/users', fn () => DB::select('select 1 as a'));
        $fake = $this->configured(['queries.enabled' => false]);
        $this->assertNull($this->app->make(Client::class)->queries());
        $this->get('/users')->assertOk();
        $this->assertSame([], $fake->queries());
    }

    public function test_requests_that_match_no_route_count_together(): void
    {
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->pushMiddleware(QueryingMiddleware::class);
        $fake = $this->fake();
        $this->get('/nope/hunter2')->assertNotFound();
        $this->assertSame([['request', '(not found)']], array_map(static fn (array $s) => [$s['kind'], $s['name']], $fake->querySources()));
    }

    public function test_queue_jobs_are_counted_apart_from_their_worker(): void
    {
        $this->createJobsTable();
        $fake = $this->fake();
        dispatch(new QueryingJob())->onConnection('database');
        $fake->reset();
        $this->work();
        $this->work(); // nothing to do: only the worker's own query
        $this->app->make(Client::class)->flushAll();

        $this->assertSame([['job', QueryingJob::class, 1]], array_map(static fn (array $s) => [$s['kind'], $s['name'], $s['runs']], $fake->querySources()));
        $statements = array_column($fake->queries(), 'sql');
        $this->assertSame(['select ? as job', 'select ? as sync'], array_slice($statements, 0, 2));
        // Deleting the finished job is part of running it; looking for the next one isn't.
        $this->assertSame([], preg_grep('/^(select|delete)/', array_slice($statements, 2), PREG_GREP_INVERT));
        $this->assertSame([], preg_grep('/reserved_at/', $statements));
    }

    public function test_a_job_that_fails_by_hand_keeps_its_later_queries(): void
    {
        $fake = $this->fake();
        $events = $this->app->make('events');
        $job = new \Illuminate\Queue\Jobs\DatabaseJob($this->app, $this->createStub(\Illuminate\Queue\DatabaseQueue::class), (object) ['payload' => '{"job":"Import@handle","displayName":"App\\\\Jobs\\\\Import"}', 'attempts' => 1], 'database', 'default');
        $events->dispatch(new JobProcessing('database', $job));
        $this->ran('select a');
        $events->dispatch(new JobFailed('database', $job, new \RuntimeException()));
        $this->ran('select b');
        $events->dispatch(new JobExceptionOccurred('database', $job, new \RuntimeException()));
        $this->ran('select worker');
        $events->dispatch(new JobProcessed('database', $job)); // a second end changes nothing
        $this->app->make(Client::class)->flushAll();
        $this->assertSame([['App\Jobs\Import', 2]], array_map(static fn (array $s) => [$s['name'], $s['queries']], $fake->querySources()));
    }

    public function test_commands_are_counted_with_what_they_call(): void
    {
        Artisan::command('app:child', function () { DB::select('select 1 as child'); });
        Artisan::command('app:parent', function () {
            DB::select('select 1 as parent');
            $this->call('app:child');
            DB::select('select 1 as parent');
        });
        Artisan::command('app:skipped', function () { DB::select('select 1 as skipped'); });
        $fake = $this->configured(['commands.ignore' => ['app:sk*']]);
        DB::select('select 1 as boot');
        $this->artisan('app:parent')->assertSuccessful();
        $this->artisan('app:skipped')->assertSuccessful();
        $this->app->make(Client::class)->flushAll();
        $this->assertSame([['command', 'app:parent', 3]], array_map(static fn (array $s) => [$s['kind'], $s['name'], $s['queries']], $fake->querySources()));
        $this->assertSame(['select ? as parent', 'select ? as child'], array_column($fake->queries(), 'sql'));
    }

    public function test_a_long_command_is_counted_in_the_minutes_it_ran(): void
    {
        $start = $now = 1_800_000_000.0; // on the hour
        $monitor = $this->make($now);
        $monitor->commandStarting($input = new \stdClass(), 'app:import');
        for ($minute = 0; $minute < 300; $minute++) {
            $now = $start + $minute * 60 + 30;
            $this->ran($minute < 60 ? 'select early' : 'select late', on: $monitor);
        }
        $monitor->ended($input);
        [$queries, $minutes, $sources] = self::items($monitor, $now);
        $this->assertCount(5, $queries);
        $this->assertSame(array_fill(0, 5, 60), array_column($queries, 'count'));
        $this->assertCount(241, $minutes); // four hours by the minute, then by the hour
        $this->assertSame(300, array_sum(array_column($minutes, 'count')));
        $this->assertSame(300, $sources[0]['queries']);
        // Repeated once, whenever that was.
        $this->assertSame(['select early' => 60, 'select late' => 240], array_filter(array_column(array_filter($queries, static fn (array $q) => $q['repeated'] > 0), 'max_repeats', 'sql')));

        // What the server wouldn't take any more is left out.
        $monitor->commandStarting($input, 'app:import');
        $this->ran('select old', on: $monitor);
        $now += 86_400;
        $this->ran('select new', on: $monitor);
        $monitor->ended($input);
        $this->assertSame(['select new'], array_column(self::items($monitor, $now)[0], 'sql'));
    }

    public function test_a_command_run_by_a_request_is_part_of_it(): void
    {
        $now = 1_800_000_000.0;
        $monitor = $this->make($now, console: false);
        $this->ran('select a', on: $monitor);
        $monitor->commandStarting($input = new \stdClass(), 'app:import');
        $this->ran('select b', on: $monitor);
        $this->assertFalse($monitor->ended($input));
        $monitor->requestHandled(Request::create('/x'));
        $this->ran('select after_the_response', on: $monitor);
        $monitor->requestEnded();
        [, , $sources] = self::items($monitor, $now);
        $this->assertSame([['request', 3]], array_map(static fn (array $s) => [$s['kind'], $s['queries']], $sources));
    }

    public function test_one_requests_shapes_are_limited(): void
    {
        $now = 1_800_000_000.0;
        $monitor = $this->make($now);
        $monitor->jobStarting($job = new \stdClass(), 'Report');
        for ($i = 0; $i < 600; $i++) {
            $this->ran("select column_$i", on: $monitor);
        }
        $this->ran('select x', connection: 'mysql://root:hunter2@db', on: $monitor);
        $monitor->ended($job);
        $items = self::items($monitor, $now);
        $this->assertCount(502, $items[0]);
        $this->assertSame([100, '(other)'], [$items[0][500]['count'], $items[0][500]['sql']]);
        $this->assertSame(['(other)', '(other)'], [$items[0][501]['sql'], $items[0][501]['connection']]);
        $this->assertStringNotContainsString('hunter2', json_encode($items));
    }

    public function test_octane_workers_start_every_request_afresh(): void
    {
        $fake = $this->fake();
        $events = $this->app->make('events');
        $handle = function (string $path) use ($events) {
            $request = Request::create($path);
            $events->dispatch(new Octane\RequestReceived($this->app, $this->app, $request));
            $this->ran('select 1');
            $events->dispatch(new \Illuminate\Foundation\Http\Events\RequestHandled($request, response('')));
            $events->dispatch(new Octane\RequestTerminated($this->app, $this->app, $request, response('')));
        };
        $this->ran('select boot');
        $handle('/a');
        $handle('/b');
        $this->assertSame([], $fake->queries()); // held for a few seconds
        $this->app->make(Client::class)->flushAll();
        $this->assertSame([2], array_column($fake->queries(), 'count'));
        $this->assertSame([2, 1], [$fake->querySources()[0]['runs'], $fake->querySources()[0]['max_queries']]);
    }

    public function test_processes_share_a_pool(): void
    {
        $pool = fn () => new QueryPool($this->path, 60);
        $now = 1_800_000_000.0;
        $lines = static fn (iterable $lines) => is_array($lines) ? $lines : iterator_to_array($lines, false);
        $q = static fn (int ...$shapes) => ['q', (int) $now, array_map(static fn (int $s) => [$s, 700], $shapes)];

        $this->assertSame([], $lines($pool()->add([['a', 'select 1'], ['a', 'select 2']], [$q(0, 1)], $now)));
        $this->assertSame([], $lines($pool()->add([['a', 'select 2'], ['b', 'select 1']], [$q(0, 1), ['r', (int) $now, 0, 30]], $now + 30)));
        $written = file_get_contents($this->path);
        $this->assertSame(1, substr_count($written, '"a","select 2"')); // once, however many processes run it

        $due = $lines($pool()->add([['b', 'select 1']], [$q(0)], $now + 61));
        [$queries, $minutes] = QueryMonitor::items($due, $now + 61);
        $this->assertSame(['a select 1' => 1, 'a select 2' => 2, 'b select 1' => 2], array_column(array_map(static fn (array $q) => ['key' => $q['connection'] . ' ' . $q['sql']] + $q, $queries), 'count', 'key'));
        $this->assertSame(30, $queries[1]['max_repeats']);
        $this->assertSame([3, 2], array_column($minutes, 'count'));

        // Emptied, and usable again.
        $this->assertSame([], $lines($pool()->add([['a', 'select 9']], [$q(0)], $now + 62)));
        $this->assertCount(2, $lines($pool()->add([], [], $now + 200)));
        // A file cut short starts over.
        file_put_contents($this->path, 'x');
        $this->assertSame([], $lines($pool()->add([['a', 'select 9']], [$q(0)], $now + 201)));
    }

    public function test_the_pool_is_bounded(): void
    {
        $pool = new QueryPool($this->path, 60);
        $now = 1_800_000_000.0;
        for ($i = 0; $i < 5; $i++) {
            $shapes = array_map(static fn (int $n) => ['a', 'select c' . ($i * 500 + $n)], range(0, 499));
            $this->assertSame([], $pool->add($shapes, [['q', (int) $now, array_map(static fn (int $n) => [$n, 700], range(0, 499))]], $now));
        }
        [$queries] = QueryMonitor::items($pool->add([['a', 'select c1']], [['q', (int) $now, [[0, 700]]]], $now + 60), $now + 60);
        $this->assertCount(2001, $queries);
        $counts = array_column($queries, 'count', 'sql');
        $this->assertSame([500, 2], [$counts['(other)'], $counts['select c1']]);

        // A pool that fills up is sent early.
        $big = [['x', $now, 0, 'slow', 1, 1, '', 'request', str_repeat('x', 3 << 20), '']];
        $this->assertSame([], $pool->add([['a', 'select 1']], $big, $now + 61));
        $this->assertNotSame([], $pool->add([['a', 'select 1']], $big, $now + 61));
    }

    public function test_a_pool_that_cannot_be_written_drops_and_counts(): void
    {
        Route::get('/users', fn () => DB::select('select 1 as a'));
        $fake = $this->configured(['queries.interval' => 60, 'queries.pool_path' => sys_get_temp_dir() . '/no/such/dir/pool']);
        $this->get('/users')->assertOk();
        $this->assertSame([], $fake->queries());
        $this->assertSame(1, $this->app->make(Client::class)->stats()['dropped_queries']);
    }

    public function test_batches_stay_under_the_servers_size_limit(): void
    {
        $fake = $this->configured(['queue.job_runs.enabled' => false]);
        for ($job = 0; $job < 4; $job++) {
            $this->monitor()->jobStarting($of = new \stdClass(), 'App\Jobs\\' . str_repeat('Long', 50) . $job);
            for ($i = 0; $i < 450; $i++) {
                $this->ran('select ' . str_repeat("a_long_column_{$job}_{$i}, ", 60) . 'id from orders', 120_000);
            }
            $this->monitor()->ended($of);
        }
        $this->app->make(Client::class)->flushAll();
        $this->assertCount(1800, $fake->queries());
        $this->assertCount(40, $fake->querySamples());
        foreach ($fake->telemetryBatches() as $batch) {
            $this->assertLessThan(256 << 10, strlen(json_encode($batch)));
            $this->assertLessThanOrEqual(500, count($batch['queries'] ?? []));
        }
    }

    public function test_a_broken_event_never_reaches_the_app(): void
    {
        $fake = $this->fake();
        $connection = $this->createStub(Connection::class);
        $connection->method('getDriverName')->willThrowException(new \RuntimeException('no driver'));
        $this->app->make('events')->dispatch(new QueryExecuted('select 1', [], null, $connection));
        $this->app->make(Client::class)->flushAll();
        $this->assertSame([], $fake->queries());
    }
}

class QueryingJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Foundation\Queue\Queueable;

    public function handle(): void
    {
        DB::select('select 1 as job');
        dispatch_sync(new QueryingSyncJob());
    }
}

class QueryingSyncJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Foundation\Queue\Queueable;

    public function handle(): void
    {
        DB::select('select 1 as sync');
    }
}

class QueryingMiddleware
{
    public function handle(Request $request, \Closure $next): mixed
    {
        DB::select('select 1 as middleware');

        return $next($request);
    }
}
