<?php

namespace Faultbox\Laravel\Tests\Feature;

require_once __DIR__ . '/../Fixtures/OctaneEvents.php';

use Faultbox\Laravel\Client;
use Faultbox\Laravel\RequestMonitor;
use Faultbox\Laravel\Support\RequestPool;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Events as Octane;

class RequestMonitorTest extends TestCase
{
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
        $app['config']->set('faultbox.requests.enabled', true);
        $app['config']->set('faultbox.requests.interval', 0); // send with every flush, except in the pooling tests
        $app['config']->set('faultbox.requests.pool_path', $this->path);
        $app['config']->set('faultbox.requests.sample_rate', 0);
    }

    private function configured(array $config): FakeTransport
    {
        foreach ($config as $key => $value) {
            $this->app['config']->set("faultbox.requests.$key", $value);
        }
        $this->refreshClient();

        return $this->fake();
    }

    private function client(): Client
    {
        return $this->app->make(Client::class);
    }

    /** @return array<string, array> totals by "METHOD route" */
    private static function byRoute(array $totals): array
    {
        return array_column(array_map(static fn (array $t) => ['key' => trim($t['method'] . ' ' . $t['route'])] + $t, $totals), null, 'key');
    }

    private static function statuses(array $total): array
    {
        return [$total['ok'], $total['client_error'], $total['server_error']];
    }

    public function test_requests_are_totalled_per_route_with_their_status(): void
    {
        $fake = $this->fake();
        Route::get('/bookings/{id}', fn (string $id) => match ($id) {
            '404' => abort(404),
            '500' => throw new \RuntimeException('broken'),
            '302' => redirect('/elsewhere'),
            default => 'ok',
        })->name('bookings.show');
        Route::post('/bookings', fn () => response('', 201));
        Route::get('/stream', fn () => response()->stream(fn () => print 'x'));
        Route::domain('{tenant}.example.com')->get('/home', fn () => 'ok');
        foreach (['1', '2?token=s3cret', '302', '404', '500'] as $id) {
            $this->get("/bookings/$id");
        }
        $this->head('/bookings/3');
        $this->post('/bookings', ['card' => '4242424242424242']);
        $this->get('/stream');
        $this->get('http://acme.example.com/home');
        $this->get('/wp-login.php');      // no such route
        $this->delete('/bookings');       // 405
        $this->options('/bookings/1');    // not counted

        $all = [];
        foreach ($fake->requests() as $total) {
            $key = trim($total['method'] . ' ' . $total['route']);
            $all[$key] = array_map(array_sum(...), array_map(null, $all[$key] ?? [0, 0, 0], self::statuses($total)));
        }
        $this->assertSame([
            'GET /bookings/{id}' => [4, 1, 1],
            'POST /bookings' => [1, 0, 0],
            'GET /stream' => [1, 0, 0],
            'GET {tenant}.example.com/home' => [1, 0, 0],
            '(not found)' => [0, 2, 0],
        ], $all);

        // What identifies someone stays in the app.
        $sent = json_encode($fake->telemetryBatches());
        foreach (['s3cret', '4242424242424242', 'acme', 'wp-login'] as $secret) {
            $this->assertStringNotContainsString($secret, $sent);
        }
        $this->assertSame(11, array_sum(array_map(fn (array $m) => array_sum(self::statuses($m)), $fake->requestMinutes())));
    }

    public function test_requests_turned_away_before_routing_are_counted(): void
    {
        $fake = $this->fake();
        Route::get('/orders', fn () => 'ok');
        $this->app->make('files')->ensureDirectoryExists(storage_path('framework'));
        $this->artisan('down');
        try {
            $this->get('/orders')->assertStatus(503);
        } finally {
            $this->artisan('up');
        }
        $this->assertSame(['(not found)' => [0, 0, 1]], array_map(self::statuses(...), self::byRoute($fake->requests())));
    }

    public function test_ignored_routes_are_not_counted(): void
    {
        $fake = $this->configured(['ignore' => ['/up', '/horizon*', 'internal.*']]);
        Route::get('/up', fn () => 'ok');
        Route::get('/horizon/api/stats', fn () => 'ok');
        Route::get('/metrics', fn () => 'ok')->name('internal.metrics');
        Route::get('/upload', fn () => 'ok');
        foreach (['/up', '/horizon/api/stats', '/metrics', '/upload'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertSame(['GET /upload'], array_keys(self::byRoute($fake->requests())));
    }

    public function test_turned_off(): void
    {
        $fake = $this->configured(['enabled' => false]);
        Route::get('/orders', fn () => 'ok');
        $this->get('/orders')->assertOk();
        $this->assertNull($this->client()->requests());
        $this->assertSame([], $fake->telemetryBatches());
    }

    public function test_failed_slow_and_sampled_requests_are_kept_as_examples(): void
    {
        $fake = $this->configured(['slow_ms' => 60_000]);
        Route::get('/orders/{order}', fn (string $order) => $order === '9' ? abort(500) : 'ok');
        $this->get('/orders/1');
        $this->get('/orders/9', ['X-Request-Id' => 'req-42']);
        $samples = $fake->requestSamples();
        $this->assertCount(1, $samples);
        $this->assertSame(['GET', '/orders/{order}', 500, 'failed', 'req-42'],
            [$samples[0]['method'], $samples[0]['route'], $samples[0]['status'], $samples[0]['kind'], $samples[0]['correlation_id']]);

        $fake = $this->configured(['slow_ms' => 0]);
        $this->get('/orders/1');
        $this->assertSame(['slow'], array_column($fake->requestSamples(), 'kind'));

        $fake = $this->configured(['slow_ms' => 60_000, 'sample_rate' => 1]);
        $this->get('/orders/1');
        $this->assertSame(['sampled'], array_column($fake->requestSamples(), 'kind'));
    }

    public function test_octane_measures_from_when_the_request_was_received(): void
    {
        $fake = $this->configured([]);
        $now = 1_797_243_440.0;
        $this->client()->setClock(function () use (&$now): float {
            return $now;
        });
        Route::get('/report', function () use (&$now) {
            $now += 1.5;

            return 'ok';
        });
        $serve = function () use (&$now): void {
            $request = Request::create('/report');
            $this->app['events']->dispatch(new Octane\RequestReceived($this->app, $this->app, $request));
            $now += 0.2;
            $this->app->make(Kernel::class)->handle($request);
            $this->app['events']->dispatch(new Octane\RequestTerminated($this->app, $this->app, $request));
        };
        $serve();
        $this->assertSame([], $fake->requests(), 'a worker holds on to its notes for a moment');
        $now += 3600; // idle: not part of any request
        $serve();
        $this->assertSame([1700, 1700], array_column($fake->requests(), 'max_ms'), 'one per hour');
        $this->assertSame(['slow', 'slow'], array_column($fake->requestSamples(), 'kind'));

        $serve();
        $this->assertCount(2, $fake->requests());
        $this->app['events']->dispatch(new Octane\WorkerStopping($this->app));
        $this->assertCount(3, $fake->requests(), 'a stopping worker leaves nothing behind');
    }

    public function test_totals_are_pooled_and_keep_their_own_period(): void
    {
        $fake = $this->configured(['interval' => 60]);
        $now = 1_797_245_970.0; // 10:59:30
        $this->client()->setClock(function () use (&$now): float {
            return $now;
        });
        Route::get('/orders', fn () => 'ok');
        $this->get('/orders');
        $now += 40; // 11:00:10
        $this->get('/orders');
        $this->assertSame([], $fake->telemetryBatches());
        $now += 30;
        $this->get('/orders');

        $this->assertCount(1, $fake->telemetryBatches());
        $this->assertSame(['2026-12-14T10:00:00.000Z' => 1, '2026-12-14T11:00:00.000Z' => 2], array_column($fake->requests(), 'ok', 'timestamp'));
        $this->assertSame(['2026-12-14T10:59:00.000Z' => 1, '2026-12-14T11:00:00.000Z' => 2], array_column($fake->requestMinutes(), 'ok', 'timestamp'));

        // The next minute starts empty; what is too old for the server is dropped.
        $this->get('/orders');
        $now += 86_400;
        $this->get('/orders');
        $this->assertSame(4, array_sum(array_column($fake->requests(), 'ok')));
    }

    public function test_many_routes_are_split_into_batches_the_server_accepts(): void
    {
        $fake = $this->fake();
        $this->client()->setDeferred(true);
        $kernel = $this->app->make(Kernel::class);
        for ($i = 0; $i < 600; $i++) {
            // The longest patterns allowed, some of them in another script.
            $uri = sprintf('r%03d/', $i) . str_repeat($i % 2 ? 'é' : 'aa', 122);
            Route::get($uri, fn () => abort(500));
        }
        for ($i = 0; $i < 600; $i++) {
            $kernel->handle(Request::create('/' . implode('/', array_map(rawurlencode(...), explode('/', sprintf('r%03d/', $i) . str_repeat($i % 2 ? 'é' : 'aa', 122))))));
        }
        $this->client()->flush();
        $this->assertCount(600, $fake->requests());
        $this->assertGreaterThan(2, count($fake->telemetryBatches()));
        foreach ($fake->telemetryBatches() as $batch) {
            $this->assertLessThanOrEqual(250, count($batch['requests'] ?? []));
            $this->assertLessThan(256 << 10, strlen(json_encode($batch, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        }
        $this->assertCount(50, $fake->requestSamples());
    }

    public function test_routes_past_the_cap_and_unusable_patterns_are_counted_as_other(): void
    {
        $now = 1_797_243_440.0;
        $notes = [];
        for ($i = 0; $i < 2_100; $i++) {
            $notes[] = [$now, 'GET', "/r$i", 200, 5];
        }
        $notes[] = ['cut short'];
        [$routes, $minutes] = RequestMonitor::items($notes, $now);
        $this->assertCount(2_001, $routes);
        $this->assertSame(['', '(other)', 100], [$routes[2_000]['method'], $routes[2_000]['route'], $routes[2_000]['ok']]);
        $this->assertSame(2_100, $minutes[0]['ok']);

        $fake = $this->fake();
        Route::get('/' . str_repeat('long/', 60), fn () => 'ok');
        $this->get('/' . str_repeat('long/', 60))->assertOk();
        $this->assertSame(['(other)'], array_keys(self::byRoute($fake->requests())));
    }

    public function test_examples_put_failures_first_and_share_the_places_out(): void
    {
        $now = 1_797_243_440.0;
        $notes = [];
        for ($i = 0; $i < 200; $i++) {
            $notes[] = [$now, 'GET', '/busy', 200, 5, 'sampled', ''];
            $notes[] = [$now, 'GET', '/slow' . ($i % 20), 200, 5000, 'slow', ''];
        }
        $notes[] = [$now, 'GET', '/broken', 500, 5, 'failed', 'req-1'];
        [, , $samples] = RequestMonitor::items($notes, $now);
        $this->assertCount(50, $samples);
        $this->assertSame('/broken', $samples[0]['route']);
        $this->assertCount(20, array_unique(array_column(array_filter($samples, fn (array $s) => $s['kind'] === 'slow'), 'route')));
    }

    public function test_the_pool_sends_early_rather_than_grow_without_limit(): void
    {
        $pool = new RequestPool($this->path, 60);
        $notes = array_fill(0, 4_000, [1_797_243_440.123, 'GET', '/' . str_repeat('x', 200), 200, 5]); // about 1 MB
        $sent = [];
        for ($i = 0; $i < 3; $i++) {
            $sent[] = iterator_count((fn () => yield from $pool->add($notes, 1_797_243_440.0))());
            clearstatcache();
            $this->assertLessThanOrEqual(2 << 20, filesize($this->path));
        }
        $this->assertSame([0, 0, 12_000], $sent);
    }

    public function test_an_unusable_pool_or_an_outage_never_breaks_a_request(): void
    {
        $fake = $this->configured(['interval' => 60, 'pool_path' => $this->path . '/missing/pool']);
        Route::get('/orders', fn () => 'ok');
        $this->get('/orders')->assertOk();
        $this->assertSame([], $fake->telemetryBatches());
        $this->assertSame(1, $this->client()->stats()['dropped_requests']);

        $this->configured(['interval' => 0]);
        $fake = $this->client()->fake(0); // no answer at all
        $this->get('/orders')->assertOk();
        $this->get('/orders')->assertOk();
        $this->assertTrue($this->client()->stats()['breaker_open']);
        $this->assertLessThanOrEqual(2, count($fake->telemetryBatches()), 'one try and its retry, then a pause');
    }
}
