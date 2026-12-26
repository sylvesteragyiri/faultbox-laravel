<?php

namespace Faultbox\Laravel\Tests\Feature;

use Faultbox\Laravel\OctaneMonitor;
use Faultbox\Laravel\QueueWorkerMonitor;
use Faultbox\Laravel\Tests\Fixtures\FailingJob;
use Faultbox\Laravel\Tests\Fixtures\SucceedingJob;
use Faultbox\Laravel\Tests\Fixtures\WorkerJob;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;

class QueueWorkersTest extends TestCase
{
    private float $now = 1_800_000_000.0;

    /** @var list<array> */
    private array $sent = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('cache.default', 'array');
    }

    private function monitor(bool $enforcesTimeouts = true): QueueWorkerMonitor
    {
        $this->sent = [];

        return new QueueWorkerMonitor(function (array $item): void {
            $this->sent[] = $item;
        }, fn (): float => $this->now, $enforcesTimeouts);
    }

    /** The states sent since the last call. */
    private function states(): array
    {
        $states = array_column($this->sent, 'state');
        $this->sent = [];

        return $states;
    }

    private function started(int $timeout = 90, bool $enforcesTimeouts = true): QueueWorkerMonitor
    {
        $monitor = $this->monitor($enforcesTimeouts);
        $monitor->starting('redis', 'default', new WorkerOptions(timeout: $timeout));
        $this->sent = [];

        return $monitor;
    }

    private function runJob(QueueWorkerMonitor $monitor, string $class, float $seconds, ?int $timeout = null): void
    {
        $monitor->looping('redis', 'default', null);
        $job = new WorkerJob($class, $timeout);
        $monitor->jobStarting($job);
        $this->now += $seconds;
        $monitor->jobEnded($job);
    }

    public function test_a_worker_reports_when_it_starts_and_once_a_minute(): void
    {
        $monitor = $this->monitor();
        $monitor->starting('redis', 'default, webhooks,default,bad name,', new WorkerOptions(timeout: 90));
        $item = $this->sent[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $item['id']);
        $this->assertGreaterThan(0, $item['memory']);
        unset($item['id'], $item['memory']);
        $this->assertSame([
            'host' => OctaneMonitor::host(), 'pid' => getmypid(), 'connection' => 'redis', 'queues' => ['default', 'webhooks'],
            'started_at' => '2027-01-15T08:00:00.000Z', 'timestamp' => '2027-01-15T08:00:00.000Z', 'state' => 'idle', 'jobs' => 0,
        ], $item);

        $id = $this->sent[0]['id'];
        for ($i = 0; $i < 100; $i++) { // five minutes of waiting for jobs
            $this->now += 3;
            $monitor->looping('redis', 'default,webhooks', null);
        }
        $this->assertCount(6, $this->sent);
        $this->assertSame([$id], array_values(array_unique(array_column($this->sent, 'id'))));
    }

    public function test_the_first_loop_announces_the_worker_on_older_laravel_versions(): void
    {
        $monitor = $this->monitor();
        $monitor->looping('redis', 'default', null);
        $this->assertSame(['idle'], $this->states());
        // Its timeout isn't known then, so the server isn't told one.
        $monitor->jobStarting(new WorkerJob('App\Jobs\Import'));
        $this->assertSame('busy', $this->sent[0]['state']);
        $this->assertArrayNotHasKey('timeout', $this->sent[0]);
    }

    public function test_a_long_job_is_announced_with_its_timeout(): void
    {
        $monitor = $this->started(timeout: 3600);
        $job = new WorkerJob('App\Jobs\ImportOrders');
        $monitor->jobStarting($job);
        $item = $this->sent[0];
        $this->assertSame(['busy', 'App\Jobs\ImportOrders', 3600, '2027-01-15T08:00:00.000Z'], [$item['state'], $item['job'], $item['timeout'], $item['job_started_at']]);
        $this->assertStringNotContainsString('s3cret', json_encode($this->sent));

        $this->now += 1200;
        $monitor->jobEnded($job);
        $this->sent = [];
        $monitor->looping('redis', 'default', null); // the next job could follow at once
        $this->assertSame([], $this->states());
        $monitor->looping('redis', 'default', null);
        $this->assertSame(1, $this->sent[0]['jobs']);
        $this->assertArrayNotHasKey('job', $this->sent[0]);
        $this->assertSame(['idle'], $this->states());
    }

    public function test_the_jobs_own_timeout_counts(): void
    {
        $monitor = $this->started(timeout: 60);
        $monitor->jobStarting(new WorkerJob('App\Jobs\Short'));
        $this->assertSame([], $this->states(), 'over before the server misses the worker');
        $monitor->jobStarting(new WorkerJob('App\Jobs\Long', 900));
        $this->assertSame(900, $this->sent[0]['timeout']);
    }

    public function test_without_pcntl_a_job_has_no_timeout(): void
    {
        $monitor = $this->started(timeout: 60, enforcesTimeouts: false);
        $monitor->jobStarting(new WorkerJob('App\Jobs\Any', 30));
        $this->assertSame(0, $this->sent[0]['timeout']);
    }

    public function test_quick_jobs_do_not_cost_a_report_each(): void
    {
        $monitor = $this->started(timeout: 3600);
        for ($i = 0; $i < 600; $i++) { // a minute of quick jobs that may take an hour
            $this->runJob($monitor, 'App\Jobs\Quick', 0.1);
        }
        $this->assertLessThanOrEqual(13, count($this->sent));
        $this->assertSame(['busy'], array_values(array_unique($this->states())));

        $monitor = $this->started(timeout: 90);
        for ($i = 0; $i < 1300; $i++) { // over two minutes on a normal worker
            $this->runJob($monitor, 'App\Jobs\Quick', 0.1);
        }
        $this->assertSame(['busy', 'busy'], $this->states(), 'a worker that never rests is busy');
    }

    public function test_a_job_after_quick_ones_is_announced_when_it_may_be_long(): void
    {
        $monitor = $this->started(timeout: 3600);
        $this->runJob($monitor, 'App\Jobs\Quick', 0.1);
        $this->runJob($monitor, 'App\Jobs\Quick', 0.1);
        $this->sent = [];
        $monitor->jobStarting(new WorkerJob('App\Jobs\ImportOrders'));
        $this->assertSame('App\Jobs\ImportOrders', $this->sent[0]['job']);
    }

    public function test_an_ended_job_is_put_right_soon(): void
    {
        $monitor = $this->started(timeout: 3600);
        $this->runJob($monitor, 'App\Jobs\Quick', 0.1);
        $this->sent = [];
        foreach ([3, 3, 3] as $seconds) {
            $this->now += $seconds;
            $monitor->looping('redis', 'default', null);
        }
        $this->assertSame(['idle'], $this->states());
    }

    public function test_it_says_why_the_worker_stopped(): void
    {
        $event = static fn (int $status = 0, ?object $options = null, mixed $reason = null) => (object) ['status' => $status, 'workerOptions' => $options, 'reason' => $reason];
        foreach ([
            [$event(reason: StopReason::MaxTime), 'max_time'],
            [$event(12), 'memory'], // Laravel 12 gives only the exit code
            [$event(0, new WorkerOptions(stopWhenEmpty: true)), 'empty'],
            [$event(0, new WorkerOptions()), null],
        ] as [$stopping, $reason]) {
            $monitor = $this->started();
            $monitor->stopping($stopping);
            $this->assertSame('stopped', $this->sent[0]['state']);
            $this->assertSame($reason, $this->sent[0]['reason'] ?? null);
            $monitor->shutdown(null);
            $this->assertCount(1, $this->sent, 'PHP shutting down afterwards is no second end');
        }

        $monitor = $this->started();
        $monitor->jobStarting(new WorkerJob('App\Jobs\Slow'));
        $monitor->jobTimedOut();
        $monitor->stopping($event(1));
        $this->assertSame('timed_out', $this->sent[0]['reason']);
        $this->assertArrayNotHasKey('job', $this->sent[0]);
    }

    public function test_a_fatal_error_is_reported(): void
    {
        $monitor = $this->started();
        $monitor->shutdown(['message' => 'Allowed memory size of 134217728 bytes exhausted']);
        $this->assertSame('memory_limit', $this->sent[0]['reason']);

        $monitor = $this->started();
        $monitor->shutdown(null);
        $this->assertSame('crashed', $this->sent[0]['reason']);

        $monitor = $this->monitor();
        $monitor->shutdown(null);
        $this->assertSame([], $this->sent, 'not a worker');
    }

    private function fakeWith(array $config = []): FakeTransport
    {
        $this->app['config']->set($config);

        return $this->refreshClient()->fake();
    }

    public function test_a_real_worker_is_followed_from_start_to_stop(): void
    {
        $this->createJobsTable();
        $fake = $this->fakeWith();
        SucceedingJob::dispatch();
        FailingJob::dispatch();
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 600, '--queue' => 'default,mail']);

        $workers = $fake->queueWorkers();
        $this->assertSame('idle', $workers[0]['state']);
        $this->assertSame(['default', 'mail'], $workers[0]['queues']);
        $this->assertSame('database', $workers[0]['connection']);
        $this->assertContains(SucceedingJob::class, array_column($workers, 'job'));
        $this->assertContains(FailingJob::class, array_column($workers, 'job'));
        $last = end($workers);
        $this->assertSame(['stopped', 'empty', 3], [$last['state'], $last['reason'], $last['jobs']], 'one job, and two tries of the other');
        $this->assertStringNotContainsString('secret-token', json_encode($workers));
    }

    public function test_a_loop_is_never_stopped_by_the_report(): void
    {
        $this->fakeWith();
        $this->assertNull($this->app->make('events')->until(new Looping('database', 'default')));
    }

    public function test_it_can_be_turned_off(): void
    {
        foreach (['faultbox.queue.workers.enabled', 'faultbox.queue.enabled'] as $setting) {
            $fake = $this->fakeWith([$setting => false]);
            $this->app->make('events')->dispatch(new Looping('database', 'default'));
            $this->app->make('events')->dispatch(new WorkerStopping());
            $this->assertSame([], $fake->queueWorkers());
            $this->app['config']->set($setting, true);
        }
    }
}

enum StopReason: string
{
    case MaxTime = 'max_time';
}
