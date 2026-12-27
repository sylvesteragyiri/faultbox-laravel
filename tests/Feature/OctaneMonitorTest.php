<?php

namespace Faultbox\Laravel\Tests\Feature;

require_once __DIR__ . '/../Fixtures/OctaneEvents.php';
require_once __DIR__ . '/../Fixtures/FrankenPhp.php';

use Faultbox\Laravel\Client;
use Faultbox\Laravel\OctaneMonitor;
use Faultbox\Laravel\Support\FileOctaneStore;
use Faultbox\Laravel\Support\Uuid;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Faultbox\Laravel\Transport\Response as HttpResponse;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Events\WorkerStarting;
use Laravel\Octane\Events\WorkerStopping;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Drives the package with Octane's events, in the order FrankenPHP was seen
 * to fire them, and checks what faultbox:flush then reports.
 */
class OctaneMonitorTest extends TestCase
{
    private string $path;

    /** Where workers that use a cache store keep local copies of their records. */
    private string $copies;

    /** What the package puts before its keys in that cache store. */
    private string $prefix;

    private float $now;

    private FakeTransport $fake;

    protected function setUp(): void
    {
        $this->now = microtime(true);
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'faultbox-octane-test-' . bin2hex(random_bytes(6));
        $this->faultboxConfig['faultbox.octane.path'] = $this->path;
        $this->faultboxConfig['faultbox.api_key'] = 'fbx_' . bin2hex(random_bytes(20)); // its own copies
        $key = md5($this->faultboxConfig['faultbox.dsn'] . "\0" . $this->faultboxConfig['faultbox.api_key'] . "\0testing");
        $this->copies = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'faultbox-octane-copies-' . $key;
        $this->prefix = 'faultbox:octane:' . $key . ':';
        $this->faultboxConfig['faultbox.octane.thresholds'] = ['reports.*' => 120, 'api/events' => 0];
        parent::setUp();
        $this->start();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->path);
        (new Filesystem())->deleteDirectory($this->copies);
        parent::tearDown();
    }

    private function start(int|\Closure $respond = 202): Client
    {
        $client = $this->app->make(Client::class);
        $client->setClock(fn (): float => $this->now);
        $this->fake = $client->fake($respond);

        return $client;
    }

    private function dispatch(object $event): void
    {
        $this->app['events']->dispatch($event);
    }

    private function receive(string $uri = 'orders/{order}', ?string $name = null, string $url = '/orders/order-991?token=s3cret', ?string $user = null): Request
    {
        $request = Request::create('https://shop.test' . $url);
        $this->dispatch(new RequestReceived($this->app, $this->app, $request));
        $route = new Route('GET', $uri, fn () => 'ok');
        $this->dispatch(new RouteMatched($name === null ? $route : $route->name($name), $request));
        if ($user !== null) {
            $this->dispatch(new Authenticated('web', new GenericUser(['id' => $user, 'email' => 'jane@example.com'])));
        }

        return $request;
    }

    private function terminate(Request $request, mixed $response = null): void
    {
        $response ??= new Response('ok');
        $this->dispatch(new RequestHandled($this->app, $request, $response));
        $this->dispatch(new RequestTerminated($this->app, $this->app, $request, $response));
    }

    /** Runs faultbox:flush and returns the report it sent, or null. */
    private function report(): ?array
    {
        $before = count($this->fake->octane());
        $this->artisan('faultbox:flush')->assertSuccessful();
        $reports = array_slice($this->fake->octane(), $before);
        $this->assertLessThanOrEqual(1, count($reports));

        return $reports[0] ?? null;
    }

    public function test_an_idle_worker_is_registered(): void
    {
        $this->assertNull($this->report(), 'nothing is sent before a worker starts');
        $this->dispatch(new WorkerStarting($this->app));

        $report = $this->report();
        $this->assertCount(1, $report['workers']);
        $this->assertUuidV7($report['workers'][0]['id']);
        $this->assertSame('idle', $report['workers'][0]['state']);
        $this->assertSame(0, $report['workers'][0]['requests']);
        $this->assertGreaterThan(0, $report['workers'][0]['memory']);
        $this->assertSame(['busy' => 0, 'total' => 1], array_intersect_key($report['saturation'][0], ['busy' => 1, 'total' => 1]));
        $this->assertArrayNotHasKey('requests', $report);
    }

    public function test_a_stuck_request_is_reported_while_it_runs_and_when_it_ends(): void
    {
        $this->dispatch(new WorkerStarting($this->app));
        $request = $this->receive(user: '42');

        $this->now += 29;
        $report = $this->report();
        $this->assertSame('busy', $report['workers'][0]['state']);
        $this->assertSame(1, $report['saturation'][0]['busy']);
        $this->assertArrayNotHasKey('requests', $report, 'not stuck yet');

        $this->now += 2;
        $running = $this->report()['requests'][0];
        $this->assertSame(['GET', '/orders/{order}', '42', 'running', true, false, 31_000], [
            $running['method'], $running['route'], $running['user_id'], $running['end'], $running['stuck'], $running['stream'], $running['duration_ms'],
        ]);

        $this->now += 9;
        $this->terminate($request);
        $ended = $this->report()['requests'][0];
        $this->assertSame([$running['id'], 'completed', 40_000], [$ended['id'], $ended['end'], $ended['duration_ms']]);
        $this->assertArrayNotHasKey('requests', $this->report(), 'an ended request is reported once');

        $sent = json_encode($this->fake->octane());
        // None of these can turn up by chance in a memory size, a timestamp or a UUID.
        foreach (['order-991', 'token', 's3cret', 'jane@example.com', 'shop.test'] as $private) {
            $this->assertStringNotContainsString($private, $sent);
        }
    }

    public function test_thresholds_apply_per_route_name_or_uri(): void
    {
        $this->dispatch(new WorkerStarting($this->app));
        $request = $this->receive('reports/{year}', 'reports.show');
        $this->now += 100;
        $this->assertArrayNotHasKey('requests', $this->report());
        $this->now += 21;
        $this->assertCount(1, $this->report()['requests']);
        $this->terminate($request);
        $this->report();

        $request = $this->receive('api/events');
        $this->now += 7200;
        $this->assertArrayNotHasKey('requests', $this->report(), '0 means it runs long by design');
        $this->terminate($request);
        $this->assertArrayNotHasKey('requests', $this->report());
    }

    /** @return array<string, array{string, string}> */
    public static function patterns(): array
    {
        return [
            'root' => ['/', '/'],
            'optional and bound parameters' => ['posts/{post:slug}/{page?}', '/posts/{post}/{page?}'],
            'unusual characters' => ['käse/@{name}', '/k*se/*{name}'],
            'too long' => ['a/' . str_repeat('b', 150) . '/{' . str_repeat('c', 100) . '}', '/a/' . str_repeat('b', 150) . '/*'],
        ];
    }

    #[DataProvider('patterns')]
    public function test_routes_are_sent_as_patterns_the_server_accepts(string $uri, string $sent): void
    {
        $this->dispatch(new WorkerStarting($this->app));
        $this->receive($uri);
        $this->now += 31;
        $this->assertSame($sent, $this->report()['requests'][0]['route']);
    }

    public function test_fast_requests_are_only_counted(): void
    {
        $this->dispatch(new WorkerStarting($this->app));
        for ($i = 0; $i < 10; $i++) {
            $this->terminate($this->receive());
            $this->now += 7; // 70 seconds in all
        }
        $report = $this->report();
        $this->assertSame(10, $report['workers'][0]['requests']);
        $this->assertArrayNotHasKey('requests', $report);
        $this->assertSame([1, 6], array_column($report['samples'], 'requests'), 'one memory sample per 30 seconds');
        $this->assertArrayNotHasKey('samples', $this->report(), 'a sample is reported once');
    }

    public function test_a_stream_says_how_it_ended(): void
    {
        $client = $this->app->make(Client::class);
        $this->dispatch(new WorkerStarting($this->app));

        $request = $this->receive('feed');
        $response = new StreamedResponse(fn () => null);
        $this->dispatch(new RequestHandled($this->app, $request, $response));
        $this->now += 40;
        $running = $this->report()['requests'][0];
        $this->assertTrue($running['stream']);
        $this->assertSame('running', $running['end']);
        $client->octane()->streamEnded(OctaneMonitor::CLIENT_GONE);
        $this->dispatch(new RequestTerminated($this->app, $this->app, $request, $response));
        $report = $this->report();
        $this->assertSame('client_gone', $report['requests'][0]['end']);
        $this->assertSame(1, $report['workers'][0]['streams']);

        // The reason must not carry over to the next stream.
        $request = $this->receive('feed');
        $this->now += 40;
        $this->terminate($request, $response);
        $this->assertSame('completed', $this->report()['requests'][0]['end']);
    }

    public function test_an_exception_while_streaming_frees_the_worker(): void
    {
        $this->dispatch(new WorkerStarting($this->app));
        $request = $this->receive('feed');
        $this->dispatch(new RequestHandled($this->app, $request, new StreamedResponse(fn () => null)));
        $this->now += 45;
        $this->dispatch(new WorkerErrorOccurred(new \RuntimeException('mid stream'), $this->app)); // no RequestTerminated follows

        $report = $this->report();
        $this->assertSame('idle', $report['workers'][0]['state']);
        $this->assertSame('error', $report['requests'][0]['end']);
    }

    public function test_a_clean_stop_is_reported_once(): void
    {
        $this->dispatch(new WorkerStarting($this->app));
        $this->dispatch(new WorkerStopping($this->app));
        $this->app->make(Client::class)->octane()->shutdown(null); // shutdown functions run after a clean stop too

        $report = $this->report();
        $this->assertSame('stopped', $report['workers'][0]['state']);
        $this->assertArrayNotHasKey('saturation', $report, 'a stopped worker is no capacity');
        $this->assertNull($this->report());
    }

    /** @return array<string, array{?array, string}> */
    public static function crashes(): array
    {
        return [
            'memory' => [['type' => E_ERROR, 'message' => 'Allowed memory size of 67108864 bytes exhausted (tried to allocate 1 bytes)'], 'memory_limit'],
            'timeout' => [['type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded'], 'timeout'],
            'fatal' => [['type' => E_ERROR, 'message' => 'Uncaught Error: secret-value'], 'fatal_error'],
            'exit' => [null, 'exit'],
            'exit after a warning' => [['type' => E_WARNING, 'message' => 'Allowed memory size'], 'exit'],
        ];
    }

    #[DataProvider('crashes')]
    public function test_a_crash_names_its_cause_and_request(?array $error, string $reason): void
    {
        $this->dispatch(new WorkerStarting($this->app));
        $this->receive();
        $this->app->make(Client::class)->octane()->shutdown($error);

        $report = $this->report();
        $this->assertSame(['crashed', $reason], [$report['workers'][0]['state'], $report['workers'][0]['reason']]);
        $this->assertSame(['crashed', false, '/orders/{order}'], [$report['requests'][0]['end'], $report['requests'][0]['stuck'], $report['requests'][0]['route']]);
        $this->assertStringNotContainsString('secret-value', json_encode($report));
        $this->assertNull($this->report());
    }

    public function test_a_worker_whose_process_is_gone_was_killed(): void
    {
        if (! is_dir('/proc/self')) {
            $this->markTestSkipped('Needs /proc.');
        }
        $this->dispatch(new WorkerStarting($this->app));
        $this->receive();
        $this->assertSame('busy', $this->report()['workers'][0]['state'], 'this process is alive');

        // The same record, as if a process that has ended had written it.
        $child = proc_open([PHP_BINARY, '-r', 'fgets(STDIN);'], [['pipe', 'r']], $pipes);
        $process = OctaneMonitor::process(proc_get_status($child)['pid']);
        fclose($pipes[0]);
        proc_close($child);
        $store = new FileOctaneStore($this->path);
        foreach ($store->all() as $id => $record) {
            if (isset($record['process'])) {
                $store->put($id, ['process' => $process] + $record);
            }
        }

        $report = $this->report();
        $this->assertSame(['crashed', 'killed'], [$report['workers'][0]['state'], $report['workers'][0]['reason']]);
        $this->assertSame('crashed', $report['requests'][0]['end']);
        $this->assertNull($this->report());
    }

    public function test_a_report_that_fails_is_sent_again(): void
    {
        $status = 503;
        $this->app['config']->set('faultbox.retries', 0);
        $this->app['config']->set('faultbox.circuit_breaker.cooldown', 0); // its clock isn't the test's
        $this->refreshClient();
        $this->start(function () use (&$status) {
            return new HttpResponse($status);
        });
        $this->dispatch(new WorkerStarting($this->app));
        $request = $this->receive();
        $this->now += 31;
        $this->terminate($request);
        $this->dispatch(new WorkerStopping($this->app));
        $failed = $this->report();

        $status = 202;
        $this->now += 60;
        $this->assertSame($failed, $this->report());
        $this->assertSame('stopped', $failed['workers'][0]['state']);
        $this->assertCount(1, $failed['requests']);
        $this->assertNull($this->report());
    }

    public function test_a_cache_store_can_share_the_state(): void
    {
        $this->app['config']->set('faultbox.octane.store', 'array');
        $this->refreshClient();
        $this->start();
        $this->dispatch(new WorkerStarting($this->app));
        $request = $this->receive();
        $this->now += 31;

        $this->assertDirectoryDoesNotExist($this->path);
        $this->assertCount(1, $this->report()['requests']);
        $this->terminate($request);
        $this->dispatch(new WorkerStopping($this->app));
        $this->assertSame('stopped', $this->report()['workers'][0]['state']);
        $this->assertNull($this->report());
    }

    /**
     * Makes the workers share a cache store that notes every call. Like the
     * stores that machines can share, and unlike Laravel's array store, it
     * has an add().
     */
    private function shareCache(): ArrayStore
    {
        $store = new class () extends ArrayStore {
            /** @var list<string> */
            public array $calls = [];

            /** @var ?\Closure(string): void called between the reading of a key and its return */
            public ?\Closure $reading = null;

            public function get($key)
            {
                $this->calls[] = "get $key";
                $value = parent::get($key);
                if ($this->reading !== null) {
                    ($this->reading)($key);
                }

                return $value;
            }

            public function put($key, $value, $seconds)
            {
                $this->calls[] = "put $key";

                return parent::put($key, $value, $seconds);
            }

            public function add($key, $value, $seconds): bool
            {
                $this->calls[] = "add $key";

                return parent::get($key) === null && parent::put($key, $value, $seconds);
            }
        };
        $this->app['cache']->extend('shared', fn ($app) => $app['cache']->repository($store));
        $this->app['config']->set('cache.stores.shared', ['driver' => 'shared']);
        $this->app['config']->set('faultbox.octane.store', 'shared');

        return $store;
    }

    /** Starts a worker with a client and store of its own, as each FrankenPHP thread has. */
    private function startWorker(): OctaneMonitor
    {
        $this->refreshClient();
        $worker = $this->start()->octane();
        $worker->workerStarting();

        return $worker;
    }

    private function serve(OctaneMonitor $worker): void
    {
        $worker->requestReceived(Request::create('https://shop.test/up'));
        $worker->routeMatched('up', null);
        $worker->requestEnded();
    }

    /** @return list<string> the state of each worker in the next report */
    private function states(): array
    {
        return array_column($this->report()['workers'] ?? [], 'state');
    }

    private function needsProc(): void
    {
        if (! is_dir('/proc/self')) {
            $this->markTestSkipped('Needs /proc.');
        }
    }

    public function test_one_request_brings_back_every_worker_after_the_cache_was_emptied(): void
    {
        $this->needsProc();
        $store = $this->shareCache();
        $workers = [];
        for ($i = 0; $i < 8; $i++) {
            $workers[] = $this->startWorker();
        }
        $workers[7]->requestReceived(null); // busy when the cache is emptied
        $before = $this->report()['workers'];
        $this->assertCount(8, $before);

        $store->flush();
        $this->assertNull($this->report());
        $this->now += 60;
        $this->serve($workers[0]);

        $after = $this->report();
        $this->assertEqualsCanonicalizing(array_column($before, 'id'), array_column($after['workers'], 'id'));
        $this->assertSame([1, 8], [$after['saturation'][0]['busy'], $after['saturation'][0]['total']]);
    }

    public function test_it_also_works_with_a_store_that_cannot_add(): void
    {
        $this->needsProc();
        $this->app['config']->set('faultbox.octane.store', 'array');
        $worker = $this->startWorker();
        $this->startWorker();
        $this->app['cache']->store('array')->flush();
        $this->now += 60;
        $this->serve($worker);
        $this->assertSame(['idle', 'idle'], $this->states());
    }

    public function test_a_worker_missing_from_the_list_is_listed_again(): void
    {
        $store = $this->shareCache();
        $worker = $this->startWorker();
        $this->assertSame(['idle'], $this->states());

        $store->forget($this->prefix . 'index');
        $this->now += 59;
        $this->serve($worker);
        $this->assertSame([], $this->states(), 'checked less than a minute ago');
        $this->now += 1;
        $this->serve($worker);
        $this->assertSame(['idle'], $this->states());
    }

    public function test_a_listed_idle_worker_keeps_its_newer_record(): void
    {
        $this->needsProc();
        $store = $this->shareCache();
        $worker = $this->startWorker();
        $idle = $this->startWorker();
        $copies = new FileOctaneStore($this->copies);
        $old = $copies->all();
        $this->serve($idle);
        foreach ($old as $id => $record) {
            $copies->put($id, $record); // as if the last writes had failed
        }

        $store->forget($this->prefix . 'index');
        $this->now += 60;
        $this->serve($worker);
        $this->assertSame([1, 1], array_column($this->report()['workers'], 'requests'));
    }

    public function test_workers_that_ended_do_not_come_back(): void
    {
        $this->needsProc();
        $store = $this->shareCache();
        $worker = $this->startWorker();
        $this->startWorker()->workerStopping();
        $this->startWorker()->shutdown(null);
        $this->assertEqualsCanonicalizing(['idle', 'stopped', 'crashed'], $this->states());
        $this->assertCount(1, (new FileOctaneStore($this->copies))->all());

        $store->flush();
        $this->now += 60;
        $this->serve($worker);
        $this->assertSame(['idle'], $this->states());
    }

    public function test_a_worker_that_stops_during_a_repair_does_not_come_back(): void
    {
        $this->needsProc();
        $store = $this->shareCache();
        $worker = $this->startWorker();
        $stopping = $this->startWorker();
        $store->flush();
        $this->now += 60;
        // The repair has found the copy and seen that it isn't listed. Before
        // it restores it, the worker stops, is reported and is forgotten.
        $reported = [];
        $store->reading = function (string $key) use ($store, $stopping, &$reported): void {
            if ($key === $this->prefix . 'index') {
                $store->reading = null;
                $stopping->workerStopping();
                $reported = $this->states();
            }
        };
        $this->serve($worker);
        $this->assertContains('stopped', $reported);
        $this->assertSame(['idle'], $this->states());
    }

    public function test_copies_from_elsewhere_are_not_restored(): void
    {
        $this->shareCache();
        $worker = $this->startWorker();
        $copies = new FileOctaneStore($this->copies);
        $record = array_values($copies->all())[0];
        $copy = function (array $changes) use ($copies, $record): string {
            $id = Uuid::v7();
            $copies->put($id, ['id' => $id] + $changes + $record);

            return $id;
        };
        $copy(['process' => getmypid() . ':0']); // the PID is the same, its start time isn't
        $copy(['host' => 'another-host']);
        $copy(['process' => null]);
        $copy(['state' => 'stopped']);

        $this->now += 60;
        $this->serve($worker);
        $this->assertSame([$record['id']], array_column($this->report()['workers'], 'id'));
    }

    public function test_copies_nobody_needs_are_deleted(): void
    {
        $this->needsProc();
        $this->shareCache();
        $worker = $this->startWorker();
        $copies = new FileOctaneStore($this->copies);
        $own = array_key_first($copies->all());
        $record = $copies->get($own);
        [$earlier, $running, $host] = [Uuid::v7(), Uuid::v7(), Uuid::v7()];
        $copies->put($earlier, ['process' => getmypid() . ':0'] + $record);
        $copies->put($running, ['process' => OctaneMonitor::process(1)] + $record); // a second server on this host
        $copies->put($host, ['host' => 'another-host'] + $record);

        $this->now += 60;
        $this->serve($worker);
        $this->assertEqualsCanonicalizing([$own, $running, $host], array_keys($copies->all()));
        $this->now += 86_400;
        $this->serve($worker);
        $this->assertEqualsCanonicalizing([$own, $running], array_keys($copies->all()), 'its process cannot be looked up');
    }

    public function test_the_list_is_read_once_a_minute_per_worker(): void
    {
        $store = $this->shareCache();
        $workers = [$this->startWorker(), $this->startWorker()];
        $other = static fn (string $call): bool => ! str_starts_with($call, 'put ');

        $store->calls = [];
        for ($i = 0; $i < 5; $i++) {
            $this->now += 11;
            array_map($this->serve(...), $workers);
        }
        $this->assertCount(30, $store->calls, 'three writes per request');
        $this->assertSame([], array_filter($store->calls, $other), 'and nothing else');

        $this->now += 5;
        array_map($this->serve(...), $workers);
        array_map($this->serve(...), $workers);
        $this->assertSame(array_fill(0, 2, 'get ' . $this->prefix . 'index'), array_values(array_filter($store->calls, $other)));
    }

    /** Starts a worker while another one holds the lock on the list. */
    private function startWorkerUnlisted(ArrayStore $store): OctaneMonitor
    {
        $lock = $store->lock($this->prefix . 'lock', 60);
        $this->assertTrue($lock->get());
        Sleep::fake(syncWithCarbon: true);
        try {
            return $this->startWorker();
        } finally {
            Sleep::fake(false);
            Carbon::setTestNow();
            $lock->release();
        }
    }

    public function test_a_worker_that_could_not_be_listed_at_start_is_listed_later(): void
    {
        $worker = $this->startWorkerUnlisted($this->shareCache());
        $this->assertSame([], $this->states());
        $this->now += 60;
        $this->serve($worker);
        $this->assertSame(['idle'], $this->states());
    }

    public function test_an_idle_worker_that_could_not_be_listed_at_start_is_listed_by_another(): void
    {
        $this->needsProc();
        $store = $this->shareCache();
        $worker = $this->startWorker();
        $this->startWorkerUnlisted($store);
        $this->assertSame(['idle'], $this->states());
        $this->now += 60;
        $this->serve($worker);
        $this->assertSame(['idle', 'idle'], $this->states());
    }

    public function test_a_failed_repair_is_tried_again_and_breaks_nothing(): void
    {
        $store = $this->shareCache();
        $worker = $this->startWorker();
        $store->flush();
        $store->reading = fn () => throw new \RuntimeException('the cache is down');
        $this->now += 60;
        $this->serve($worker);
        $store->reading = null;
        $this->assertSame([], $this->states());

        $this->now += 60;
        $this->serve($worker);
        $this->assertSame(2, $this->report()['workers'][0]['requests'], 'no request was missed');
    }

    public function test_copies_that_cannot_be_written_break_nothing(): void
    {
        file_put_contents($this->copies, 'a file where the directory should be');
        try {
            $store = $this->shareCache();
            $worker = $this->startWorker();
            $this->serve($worker);
            $this->assertSame(1, $this->report()['workers'][0]['requests']);

            $store->flush();
            $this->now += 60;
            $this->serve($worker);
            $this->assertSame(2, $this->report()['workers'][0]['requests'], 'it still lists itself');
            $worker->workerStopping();
            $this->assertSame(['stopped'], $this->states());
        } finally {
            unlink($this->copies);
        }
    }

    public function test_a_broken_store_never_breaks_a_request(): void
    {
        file_put_contents($this->path, 'a file where the directory should be');
        try {
            $this->dispatch(new WorkerStarting($this->app));
            $this->terminate($this->receive());
            $this->assertNull($this->report());
        } finally {
            unlink($this->path);
        }
    }

    public function test_it_can_be_turned_off(): void
    {
        $this->app['config']->set('faultbox.octane.enabled', false);
        $this->refreshClient();
        $this->start();
        $this->dispatch(new WorkerStarting($this->app));
        $this->receive();
        $this->assertNull($this->report());
        $this->assertDirectoryDoesNotExist($this->path);
    }

    public function test_the_flush_is_scheduled_every_minute(): void
    {
        $events = array_filter($this->app->make(Schedule::class)->events(), fn ($e) => str_contains((string) $e->command, 'faultbox:flush'));
        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', reset($events)->expression);
    }
}
