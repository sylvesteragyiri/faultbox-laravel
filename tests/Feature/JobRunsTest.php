<?php

namespace Faultbox\Laravel\Tests\Feature;

require_once __DIR__ . '/../Fixtures/Notifications.php';
require_once __DIR__ . '/../Fixtures/JobRuns.php';

use Faultbox\Laravel\Client;
use Faultbox\Laravel\Tests\Fixtures\FailingJob;
use Faultbox\Laravel\Tests\Fixtures\InterruptedJob;
use Faultbox\Laravel\Tests\Fixtures\ManualFailJob;
use Faultbox\Laravel\Tests\Fixtures\NamedJob;
use Faultbox\Laravel\Tests\Fixtures\OrderPlaced;
use Faultbox\Laravel\Tests\Fixtures\QueuedInvoicePaid;
use Faultbox\Laravel\Tests\Fixtures\QueuedReceipt;
use Faultbox\Laravel\Tests\Fixtures\ReleasingJob;
use Faultbox\Laravel\Tests\Fixtures\SendOrderConfirmation;
use Faultbox\Laravel\Tests\Fixtures\SucceedingJob;
use Faultbox\Laravel\Tests\Fixtures\TimingOutJob;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class JobRunsTest extends TestCase
{
    private FakeTransport $fake;

    private float $now = 1_000_000.0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createJobsTable();
        $this->fake = $this->fake();
        $this->client()->setClock(fn (): float => $this->now);
    }

    private function client(): Client
    {
        return $this->app->make(Client::class);
    }

    /** What a stopping worker sends. */
    private function stopWorker(): void
    {
        event(new WorkerStopping(0));
    }

    /** @return list<array> */
    private function runs(): array
    {
        return array_merge([], ...array_map(static fn (array $b) => $b['jobs'] ?? [], $this->fake->telemetryBatches()));
    }

    public function test_a_successful_run_is_buffered_then_sent_when_the_worker_stops(): void
    {
        SucceedingJob::dispatch()->onConnection('database');
        $this->work();
        $this->assertSame([], $this->runs(), 'one run is not worth an HTTP call');

        $this->stopWorker();
        $runs = $this->runs();
        $this->assertCount(1, $runs);
        $run = $runs[0];
        $this->assertUuidV7($run['id']);
        $this->assertSame(SucceedingJob::class, $run['job']);
        $this->assertSame('job', $run['kind']);
        $this->assertSame('succeeded', $run['outcome']);
        $this->assertSame(1, $run['attempt']);
        $this->assertSame('default', $run['queue']);
        $this->assertSame('database', $run['connection']);
        $this->assertNotEmpty($run['job_id']);
        $this->assertNotEmpty($run['uuid']);
        $this->assertIsInt($run['duration_ms']);
        $this->assertIsInt($run['wait_ms'], 'the dispatch stamp gives the queue wait');
        $this->assertGreaterThanOrEqual(0, $run['wait_ms']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $run['started_at']);
    }

    public function test_runs_are_sent_once_the_interval_passes(): void
    {
        SucceedingJob::dispatch()->onConnection('database');
        SucceedingJob::dispatch()->onConnection('database');
        $this->work();
        $this->assertSame([], $this->runs());

        $this->now += 61; // past the 60-second interval
        $this->work();
        $this->assertCount(2, $this->runs(), 'both runs go out in one batch');
        $this->assertCount(1, $this->fake->telemetryBatches());
    }

    public function test_each_attempt_has_its_outcome(): void
    {
        FailingJob::dispatch()->onConnection('database'); // 2 tries
        $this->work();
        $this->work();
        ManualFailJob::dispatch()->onConnection('database');
        $this->work();
        TimingOutJob::dispatch()->onConnection('database');
        $this->work();
        ReleasingJob::dispatch()->onConnection('database');
        $this->work(); // released by the job itself
        $this->work(); // attempt 2 is past the worker's --tries=1
        $this->stopWorker();

        $runs = $this->runs();
        $this->assertSame(
            [[FailingJob::class, 'released', 1], [FailingJob::class, 'failed', 2], [ManualFailJob::class, 'failed', 1],
                [TimingOutJob::class, 'timed_out', 1], [ReleasingJob::class, 'released', 1], [ReleasingJob::class, 'failed', 2]],
            array_map(static fn (array $r) => [$r['job'], $r['outcome'], $r['attempt']], $runs),
        );
        $this->assertArrayHasKey('wait_ms', $runs[0]);
        $this->assertArrayNotHasKey('wait_ms', $runs[1], 'a retry re-uses the first dispatch stamp, so no wait');
        $this->assertSame($runs[0]['uuid'], $runs[1]['uuid'], 'attempts share the job UUID');
        $this->assertSame(2, $runs[1]['max_tries']);
        // Failed runs carry the ID the failure was reported with, so they link up.
        $this->assertSame($this->fake->queueFailures()[0]['job']['id'], $runs[1]['job_id']);
        // Never the payload or constructor arguments.
        $json = json_encode($this->fake->telemetryBatches());
        $this->assertStringNotContainsString('secret-token', $json);
        $this->assertStringNotContainsString('Payment provider', $json, 'exception text stays in the failure path');
    }

    public function test_wrapped_jobs_report_the_inner_class_and_kind(): void
    {
        Notification::route('mail', 'customer@example.com')->notify(new QueuedInvoicePaid());
        Mail::to('customer@example.com')->queue(new QueuedReceipt());
        Event::listen(OrderPlaced::class, SendOrderConfirmation::class);
        event(new OrderPlaced());
        dispatch(function () {
        })->onConnection('database');
        NamedJob::dispatch()->onConnection('database');
        for ($i = 0; $i < 5; $i++) {
            $this->work();
        }
        $this->stopWorker();

        $this->assertSame(
            [[QueuedInvoicePaid::class, 'notification'], [QueuedReceipt::class, 'mail'], [SendOrderConfirmation::class, 'listener'],
                ['Closure', 'job'], [NamedJob::class, 'job']],
            array_map(static fn (array $r) => [$r['job'], $r['kind']], $this->runs()),
        );
        $json = json_encode($this->fake->telemetryBatches());
        $this->assertStringNotContainsString('customer@example.com', $json);
        $this->assertStringNotContainsString('jane@example.com', $json, 'a free-text displayName falls back to the class');
    }

    public function test_a_job_interrupted_by_the_worker_stopping_is_not_reported(): void
    {
        SucceedingJob::dispatch()->onConnection('database');
        $this->work();
        InterruptedJob::dispatch()->onConnection('database');
        $this->work(); // WorkerStopping fires mid-job and sends what had finished

        $this->assertSame([SucceedingJob::class], array_column($this->runs(), 'job'));
        $this->stopWorker();
        $this->assertSame([SucceedingJob::class], array_column($this->runs(), 'job'), 'the interrupted attempt never finished');
    }

    public function test_job_runs_can_be_turned_off(): void
    {
        $this->app['config']->set('faultbox.queue.job_runs.enabled', false);
        $this->refreshClient();
        $this->fake = $this->fake();

        SucceedingJob::dispatch()->onConnection('database');
        $this->work();
        $this->stopWorker();
        $this->assertNull($this->client()->jobRuns());
        $this->assertSame([], $this->runs());
    }

    public function test_sync_jobs_are_not_worker_runs(): void
    {
        SucceedingJob::dispatch()->onConnection('sync');
        $this->stopWorker();
        $this->assertSame([], $this->runs());
    }

    public function test_an_outage_never_breaks_the_worker(): void
    {
        $this->fake = $this->client()->fake(503);
        SucceedingJob::dispatch()->onConnection('database');
        $this->work();
        $this->stopWorker();
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('jobs')->count(), 'the job still ran');
        $this->assertTrue($this->client()->stats()['breaker_open'], 'the 503 opens the circuit breaker');

        // While the breaker is open, nothing more is sent.
        SucceedingJob::dispatch()->onConnection('database');
        $this->work();
        $sent = count($this->fake->sent());
        $this->stopWorker();
        $this->assertSame($sent, count($this->fake->sent()));
    }
}
