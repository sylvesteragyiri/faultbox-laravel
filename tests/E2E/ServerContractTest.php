<?php

namespace Faultbox\Laravel\Tests\E2E;

require_once __DIR__ . '/../Fixtures/OctaneEvents.php';
require_once __DIR__ . '/../Fixtures/FrankenPhp.php';

use Faultbox\Laravel\Client;
use Faultbox\Laravel\Facades\Faultbox;
use Faultbox\Laravel\OctaneMonitor;
use Faultbox\Laravel\Tests\Fixtures\FailingJob;
use Faultbox\Laravel\Tests\Fixtures\LocalHttpServer;
use Faultbox\Laravel\Tests\Fixtures\ManualFailJob;
use Faultbox\Laravel\Tests\TestCase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Events as Octane;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends real events to a running Faultbox server and checks that each one is
 * accepted. The server validates strictly, so a 202 proves the payload
 * matches the v1 contract.
 *
 *   FAULTBOX_E2E_DSN=http://localhost:8080 FAULTBOX_E2E_KEY=fbx_... vendor/bin/phpunit --testsuite E2E
 */
class ServerContractTest extends TestCase
{
    protected function setUp(): void
    {
        if (! getenv('FAULTBOX_E2E_DSN') || ! getenv('FAULTBOX_E2E_KEY')) {
            $this->markTestSkipped('Set FAULTBOX_E2E_DSN and FAULTBOX_E2E_KEY to run against a real server.');
        }
        $this->faultboxConfig = [
            'faultbox.dsn' => getenv('FAULTBOX_E2E_DSN'),
            'faultbox.api_key' => getenv('FAULTBOX_E2E_KEY'),
            'faultbox.environment' => getenv('FAULTBOX_E2E_ENVIRONMENT') ?: 'testing',
            'faultbox.release' => 'e2e-' . date('Ymd'),
            'faultbox.retries' => 2,
            'faultbox.cache.interval' => 0, // no pooling: send cache totals with each flush
            'faultbox.outgoing.enabled' => true,
            'faultbox.outgoing.interval' => 0,
            'faultbox.outgoing.slow_ms' => 0, // every call is a sample
            'faultbox.requests.enabled' => true,
            'faultbox.requests.interval' => 0,
            'faultbox.requests.sample_rate' => 1, // every request is an example
            'faultbox.queries.enabled' => true,
            'faultbox.queries.interval' => 0,
            'faultbox.queries.slow_ms' => 0, // every query is an example
            'faultbox.schedule.pool_path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'faultbox-schedule-e2e-' . getmypid(),
            'faultbox.octane.path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'faultbox-octane-e2e-' . getmypid(),
            'cache.default' => 'array',
        ];
        parent::setUp();
    }

    private function client(): Client
    {
        return $this->app->make(Client::class);
    }

    private function assertAccepted(string $what): void
    {
        $response = $this->client()->lastResponse();
        $this->assertNotNull($response, "$what: nothing was sent");
        $this->assertSame(202, $response->status, "$what: server answered {$response->status} {$response->body} {$response->error}");
    }

    public function test_exception_from_an_http_request(): void
    {
        Route::post('/checkout/{cart}', fn () => throw new \RuntimeException('Card declined for cart 991'))->name('checkout.store');

        $this->post('/checkout/991?coupon=XMAS&token=abc', ['card' => '4242424242424242'], ['User-Agent' => 'faultbox-e2e'])
            ->assertStatus(500);

        $this->assertAccepted('HTTP exception');
    }

    public function test_message_with_context(): void
    {
        Faultbox::setContext(['tenant' => 'acme', 'nested' => ['deep' => ['deeper' => [1, 2, 3]]]]);
        Faultbox::captureMessage('Payment reconciliation failed', 'warning');

        $this->assertAccepted('message');
    }

    public function test_large_event_is_gzipped_and_accepted(): void
    {
        Faultbox::captureException(new \RuntimeException(str_repeat('long message ', 500)), [
            'blob' => str_repeat('x', 20_000),
        ]);

        $this->assertAccepted('large event');
    }

    public function test_chained_exception(): void
    {
        report(new \RuntimeException('outer', 0, new \PDOException('SQLSTATE[HY000] [2002] Connection refused')));

        $this->assertAccepted('chained exception');
    }

    public function test_terminal_queue_failure(): void
    {
        $this->createJobsTable();
        FailingJob::dispatch('E2E job failure')->onConnection('database');
        $this->work();
        $this->work();

        $this->assertAccepted('terminal queue failure');
    }

    public function test_manual_queue_failure(): void
    {
        $this->createJobsTable();
        ManualFailJob::dispatch()->onConnection('database');
        $this->work();

        $this->assertAccepted('manual queue failure');
    }

    public function test_artisan_command(): void
    {
        $this->artisan('faultbox:test')->assertSuccessful();
    }

    public function test_notifications_batch_is_accepted_once(): void
    {
        require_once __DIR__ . '/../Fixtures/Notifications.php';
        $this->app['config']->set('mail.default', 'array');
        \Illuminate\Support\Facades\Notification::route('mail', 'customer@example.com')
            ->notifyNow(new \Faultbox\Laravel\Tests\Fixtures\InvoicePaid());
        $batches = $this->client()->telemetryBatches();
        $this->assertCount(1, $batches);

        $first = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertSame(202, $first->status, "notifications: {$first->status} {$first->body}");
        $this->assertStringContainsString('"status":"accepted"', $first->body);
        // A retry of the same batch is acknowledged, not counted again.
        $again = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertStringContainsString('"status":"duplicate"', $again->body);
    }

    public function test_mail_and_commands_are_accepted(): void
    {
        require_once __DIR__ . '/../Fixtures/Mail.php';
        $this->app['config']->set('mail.default', 'array');
        $this->app['config']->set('mail.mailers.array', ['transport' => 'array']);
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->rerouteSymfonyCommandEvents();
        \Illuminate\Support\Facades\Artisan::command('app:e2e-sync', fn () => 0);

        \Illuminate\Support\Facades\Mail::to('customer@example.com')->send(new \Faultbox\Laravel\Tests\Fixtures\OrderShipped());
        \Illuminate\Support\Facades\Mail::raw('Plain', fn ($m) => $m->to('ops@example.com'));
        \Illuminate\Support\Facades\Artisan::call('app:e2e-sync');
        $batches = $this->client()->telemetryBatches();
        $this->assertCount(1, $batches);
        $this->assertCount(2, $batches[0]['mails']);
        $this->assertCount(1, $batches[0]['commands']);

        $response = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertSame(202, $response->status, "telemetry: {$response->status} {$response->body}");
        $this->assertStringContainsString('"count":3', $response->body);
    }

    public function test_cache_totals_are_accepted(): void
    {
        \Illuminate\Support\Facades\Cache::remember('users:42:profile', 60, fn () => 'a');
        \Illuminate\Support\Facades\Cache::get('users:42:profile');
        $batches = $this->client()->telemetryBatches();
        $this->assertCount(1, $batches);
        $this->assertSame('users:*:profile', $batches[0]['cache'][0]['key']);

        $response = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertSame(202, $response->status, "cache: {$response->status} {$response->body}");
        $this->assertStringContainsString('"count":1', $response->body);
    }

    public function test_scheduled_tasks_are_accepted(): void
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->rerouteSymfonyCommandEvents();
        $marker = $this->app['config']->get('faultbox.schedule.pool_path');
        @unlink($marker);
        $schedule = $this->app->make(\Illuminate\Console\Scheduling\Schedule::class);
        $schedule->call(fn () => null)->everyMinute()->description('Prune old carts');
        $schedule->call(fn () => throw new \RuntimeException('ERP is down'))->everyMinute();
        $schedule->call(fn () => null)->everyMinute()->when(false);
        $schedule->command('app:sync --token=abc')->yearly()->timezone('Africa/Accra');
        $schedule->job(new \Faultbox\Laravel\Tests\Fixtures\SucceedingJob())->weekdays()->at('8:00');
        $schedule->exec('"C:\\Program Files\\backup.exe" --all')->cron('0 0 31 2 *'); // never
        \Illuminate\Support\Facades\Artisan::call('schedule:run');
        @unlink($marker);
        $batches = $this->client()->telemetryBatches();
        $this->assertCount(1, $batches);
        $this->assertSame(['succeeded', 'failed', 'skipped'], array_column($batches[0]['scheduled_runs'], 'status'));

        $response = $this->client()->sendNow(Client::TELEMETRY_PATH, ['scheduled_runs' => $batches[0]['scheduled_runs'], 'scheduled_tasks' => $batches[0]['scheduled_tasks']] + array_intersect_key($batches[0], ['batch_id' => 1, 'environment' => 1]));
        $this->assertSame(202, $response->status, "schedule: {$response->status} {$response->body}");
        $this->assertGreaterThanOrEqual(6, count($batches[0]['scheduled_tasks']));
    }

    public function test_job_runs_are_accepted(): void
    {
        $this->createJobsTable();
        \Faultbox\Laravel\Tests\Fixtures\SucceedingJob::dispatch()->onConnection('database');
        FailingJob::dispatch()->onConnection('database');
        $this->work();
        $this->work(); // FailingJob attempt 1: released
        $this->work(); // attempt 2: failed, also reported as a failed job
        $batches = array_values(array_filter($this->client()->telemetryBatches(true), fn (array $b) => isset($b['jobs'])));
        $this->assertCount(1, $batches);
        $this->assertSame(['succeeded', 'released', 'failed'], array_column($batches[0]['jobs'], 'outcome'));

        $response = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertSame(202, $response->status, "job runs: {$response->status} {$response->body}");
        $this->assertStringContainsString('"count":3', $response->body);
    }

    public function test_queue_sizes_are_accepted(): void
    {
        $this->createJobsTable();
        $this->app['config']->set('queue.default', 'database');
        \Faultbox\Laravel\Tests\Fixtures\SucceedingJob::dispatch();
        \Faultbox\Laravel\Tests\Fixtures\SucceedingJob::dispatch()->delay(600);
        $this->assertSame(1, $this->client()->reportQueueSizes());
        $this->assertAccepted('queue sizes');
        $this->assertStringContainsString('"count":1', $this->client()->lastResponse()->body);
    }

    public function test_queue_workers_are_accepted(): void
    {
        $worker = $this->client()->queueWorkers();
        $worker->starting('redis', 'default,webhooks', new \Illuminate\Queue\WorkerOptions(timeout: 90));
        $this->assertAccepted('a worker that starts');
        $job = new \Faultbox\Laravel\Tests\Fixtures\WorkerJob('App\\Jobs\\ImportOrders', 3600);
        $worker->jobStarting($job);
        $this->assertAccepted('a worker with a long job');
        $worker->jobEnded($job);
        $worker->stopping(new \Illuminate\Queue\Events\WorkerStopping(12));
        $this->assertAccepted('a worker that stops');
        $this->assertStringContainsString('"count":1', $this->client()->lastResponse()->body);
    }

    public function test_outgoing_calls_are_accepted(): void
    {
        $server = new LocalHttpServer();
        try {
            Http::get($server->url . '/status/200?token=s3cret');
            Http::post($server->url . '/status/503/orders/991');
            rescue(fn () => Http::get('http://' . LocalHttpServer::closedHost() . '/v1/down'), report: false);
        } finally {
            $server->stop();
        }
        Http::fake(['*' => Http::response('', 429)]);
        foreach (['https://shop.example.com:8443/', 'http://[::1]:9200/_search', 'https://bücher.example/a%20b/'] as $url) {
            Http::get($url);
        }
        $batches = $this->client()->telemetryBatches();
        $this->assertCount(1, $batches);
        $this->assertGreaterThanOrEqual(5, count($batches[0]['outgoing']));
        $this->assertCount(6, $batches[0]['outgoing_samples']);

        $response = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertSame(202, $response->status, "outgoing: {$response->status} {$response->body}");
    }

    public function test_requests_are_accepted(): void
    {
        $this->client()->setDeferred(true);
        Route::get('/orders/{order}/{tab?}', fn () => 'ok');
        Route::domain('{tenant}.example.com')->post('/käse/@{name}', fn () => abort(503));
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        foreach ([['GET', '/orders/991?token=abc'], ['POST', 'http://acme.example.com/k%C3%A4se/@jane'], ['GET', '/wp-login.php']] as [$method, $url]) {
            $kernel->handle(\Illuminate\Http\Request::create($url, $method));
        }
        $batches = array_values(array_filter($this->client()->telemetryBatches(), fn (array $b) => isset($b['requests'])));
        $this->assertCount(1, $batches);
        $this->assertSame(['/orders/{order}/{tab?}', '{tenant}.example.com/käse/@{name}', '(not found)'], array_column($batches[0]['requests'], 'route'));
        $this->assertCount(3, $batches[0]['request_samples']);

        $response = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertSame(202, $response->status, "requests: {$response->status} {$response->body}");
    }

    public function test_breakdowns_are_accepted(): void
    {
        $this->app->setBasePath(dirname(__DIR__, 2)); // so this test is "the app"
        $this->refreshClient();
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response('', 503)]);
        Route::get('/invoices/{id}', function () {
            foreach (['select * from "invoices" where "id" = 42', 'select \'é\' from ' . str_repeat('x', 3000)] as $sql) {
                event(new \Illuminate\Database\Events\QueryExecuted($sql, [], 20, \Illuminate\Support\Facades\DB::connection('testing')));
            }
            \Illuminate\Support\Facades\Http::get('https://api.example.com:8443/v1/customers/cus_9s6?key=abc');

            return 'ok';
        });
        $this->client()->setDeferred(true);
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle(\Illuminate\Http\Request::create('/invoices/42'));
        $batches = $this->client()->telemetryBatches();
        $breakdown = array_merge(...array_column($batches, 'request_samples'))[0]['breakdown'];
        $this->assertSame([2, 1, ['query', 'query', 'call']], [$breakdown['queries'], $breakdown['calls'], array_column($breakdown['parts'], 'kind')]);
        $this->assertStringStartsWith('tests/E2E/ServerContractTest.php:', $breakdown['parts'][2]['origin']);
        $this->assertCount(3, array_column($breakdown['parts'], 'start_us'));
        foreach ($batches as $batch) {
            $response = $this->client()->sendNow(Client::TELEMETRY_PATH, $batch);
            $this->assertSame(202, $response->status, "breakdown: {$response->status} {$response->body}");
        }
    }

    public function test_queries_are_accepted(): void
    {
        Route::get('/orders/{order}', function () {
            for ($i = 0; $i < 12; $i++) {
                DB::select("select ? as \"größe\", 'it''s hunter2' as b, 1.5 as c, $i as d", [$i]);
            }
        });
        $this->client()->setDeferred(true);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $kernel->handle(\Illuminate\Http\Request::create('/orders/991?token=abc'));
        $this->client()->queries()->requestEnded();
        // A job, a command and what is past the caps, on a read replica.
        $monitor = $this->client()->queries();
        foreach ([['jobStarting', 'App\Jobs\Import'], ['commandStarting', 'app:import'], ['commandStarting', 'no spaces allowed']] as [$start, $name]) {
            $monitor->$start($of = new \stdClass(), $name);
            $event = new \Illuminate\Database\Events\QueryExecuted('update "a" set b = 5', [], 20_000, DB::connection());
            $event->connectionName = 'pgsql::read';
            $monitor->record($event);
            $monitor->ended($of);
        }
        $batches = array_values(array_filter($this->client()->telemetryBatches(true), fn (array $b) => isset($b['queries'])));
        $this->assertCount(1, $batches);
        $this->assertSame(['request', 'job', 'command', ''], array_column($batches[0]['query_sources'], 'kind'));
        $this->assertSame(['slow', 'repeated'], array_values(array_unique(array_column($batches[0]['query_samples'], 'kind'))));
        $this->assertStringNotContainsString('hunter2', json_encode($batches));

        $response = $this->client()->sendNow(Client::TELEMETRY_PATH, $batches[0]);
        $this->assertSame(202, $response->status, "queries: {$response->status} {$response->body}");
    }

    public function test_octane_reports_are_accepted(): void
    {
        $now = microtime(true) - 300;
        $client = $this->client();
        $client->setClock(function () use (&$now): float {
            return $now;
        });
        $request = function (string $uri, mixed $response = null): void {
            $request = \Illuminate\Http\Request::create('https://shop.test/orders/991?token=abc');
            $this->app['events']->dispatch(new Octane\RequestReceived($this->app, $this->app, $request));
            $this->app['events']->dispatch(new RouteMatched(new \Illuminate\Routing\Route('GET', $uri, fn () => 'ok'), $request));
            if ($response !== null) {
                $this->app['events']->dispatch(new Octane\RequestHandled($this->app, $request, $response));
            }
        };
        $flush = function (): void {
            $this->artisan('faultbox:flush')->assertSuccessful();
            $this->assertAccepted('Octane report');
        };

        try {
            // Idle, a stuck stream, then a crash: every shape the server validates.
            $this->app['events']->dispatch(new Octane\WorkerStarting($this->app));
            $flush();
            $request('posts/{post:slug}/{page?}', new StreamedResponse(fn () => null));
            $now += 40;
            $flush();
            $client->octane()->streamEnded(OctaneMonitor::CLIENT_GONE);
            $this->app['events']->dispatch(new Octane\RequestTerminated($this->app, $this->app, new \Illuminate\Http\Request(), new StreamedResponse(fn () => null)));
            $request('käse/@{name}');
            $client->octane()->shutdown(['type' => E_ERROR, 'message' => 'Allowed memory size of 1 bytes exhausted']);
            $flush();
        } finally {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->app['config']->get('faultbox.octane.path'));
        }
    }

    public function test_wrong_key_is_rejected_without_throwing(): void
    {
        $this->app['config']->set('faultbox.api_key', 'fbx_' . str_repeat('A', 43));
        $client = $this->refreshClient();

        report(new \RuntimeException('with a revoked key'));

        $this->assertSame(401, $client->lastResponse()?->status);
        $this->assertSame('invalid_api_key', $client->lastResponse()?->errorCode());
    }
}
