<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\Uuid;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\SyncJob;

/**
 * Tells Faultbox that this queue worker is running, for the Jobs page and the
 * "queue has no worker" alert. Works through Laravel's worker events, so for
 * queue:work and Horizon and with any driver.
 *
 * A worker reports when it starts, about once a minute while it loops, and
 * when it stops. It can't report while it runs a job, so a job that may
 * outlast the server's patience is announced before it starts, with its
 * timeout: until that has passed, silence means busy and not gone.
 *
 * Only the job's class is sent, never its payload or arguments.
 */
final class QueueWorkerMonitor
{
    /** Seconds between two reports. The server takes a worker for gone after three minutes. */
    private const EVERY = 60.0;

    /** Seconds before a report that turned out wrong is put right. */
    private const CORRECT_AFTER = 5.0;

    /**
     * Seconds a job may take without being announced: together with EVERY it
     * stays below the server's three minutes.
     */
    private const SHORT = 90;

    /** Seconds within which a job counts as quick. */
    private const QUICK = 30.0;

    private const MAX_QUEUES = 50;

    /** Job classes remembered at most. */
    private const MAX_CLASSES = 200;

    /** What every report about this worker says; null while there is none. */
    private ?array $worker = null;

    /** The worker's --timeout in seconds, 0 for none, null when Laravel doesn't tell. */
    private ?int $timeout = null;

    /** @var array{object: int, name: string, started: float, timeout: ?int}|null */
    private ?array $job = null;

    private int $jobs = 0;

    /** Whether a job ran since the last loop: the next one may follow at once. */
    private bool $ranJob = false;

    private bool $timedOut = false;

    private float $sentAt = 0.0;

    private bool $sentBusy = false;

    /** @var array<string, bool> per job class, whether its last run here was quick */
    private array $quick = [];

    /**
     * @param \Closure(array): void $send
     * @param \Closure(): float $clock
     * @param bool $enforcesTimeouts whether Laravel can end a job at its timeout (it needs pcntl)
     */
    public function __construct(
        private readonly \Closure $send,
        private readonly \Closure $clock,
        private readonly bool $enforcesTimeouts,
    ) {
    }

    /** The worker starts. Laravel announces it since 12.19; before, the first loop does. */
    public function starting(string $connection, string $queues, ?object $options): void
    {
        $this->worker = [
            'id' => Uuid::v7(),
            'host' => OctaneMonitor::host(),
            'pid' => getmypid() ?: 0,
            'connection' => $connection,
            // The server refuses names with spaces, and with them the report.
            'queues' => array_slice(array_values(array_unique(array_filter(
                array_map('trim', explode(',', $queues)),
                static fn (string $queue) => strlen($queue) <= 255 && preg_match('/^[^\s\p{C}]+$/u', $queue) === 1,
            ))), 0, self::MAX_QUEUES),
            'started_at' => self::timestamp(($this->clock)()),
        ];
        $this->timeout = $this->enforcesTimeouts ? null : 0;
        $this->readOptions($options);
        $this->job = null;
        $this->jobs = 0;
        $this->ranJob = $this->timedOut = false;
        $this->report();
    }

    /** The worker is about to look for a job. */
    public function looping(string $connection, string $queues, ?object $options): void
    {
        if ($this->worker === null) {
            $this->starting($connection, $queues, $options);

            return;
        }
        $this->job = null; // its end was never announced
        if ($this->ranJob) {
            // On a busy queue the next job follows at once, and says more
            // about this worker than the moment in between.
            $this->ranJob = false;

            return;
        }
        if ($this->due() || ($this->sentBusy && $this->since() >= self::CORRECT_AFTER)) {
            $this->report();
        }
    }

    public function jobStarting(Job $job): void
    {
        if ($this->worker === null || $job instanceof SyncJob) {
            return; // not in a worker's loop, or run inside another job
        }
        $command = $job->payload()['data']['commandName'] ?? null;
        $name = JobRunMonitor::jobName($job, is_string($command) ? $command : null);
        $timeout = ! $this->enforcesTimeouts ? 0 : ($job->timeout() === null ? $this->timeout : min(max(0, (int) $job->timeout()), 1_000_000_000));
        $this->job = ['object' => spl_object_id($job), 'name' => $name, 'started' => ($this->clock)(), 'timeout' => $timeout];

        $long = $timeout === null || $timeout === 0 || $timeout > self::SHORT;
        // Many quick jobs in a row must not each cost a call to Faultbox.
        $quick = $this->quick[$name] ?? false;
        if ($this->due() || ($long && (! $quick || $this->since() >= self::CORRECT_AFTER))) {
            $this->report();
        }
    }

    public function jobEnded(Job $job): void
    {
        if ($this->worker === null || $this->job === null || $this->job['object'] !== spl_object_id($job)) {
            return;
        }
        $this->jobs++;
        $this->ranJob = true;
        if (isset($this->quick[$this->job['name']]) || count($this->quick) < self::MAX_CLASSES) {
            $this->quick[$this->job['name']] = ($this->clock)() - $this->job['started'] < self::QUICK;
        }
        $this->job = null;
    }

    /** The job ran past its timeout; the worker stops next. */
    public function jobTimedOut(): void
    {
        $this->timedOut = true;
    }

    /** The worker stops. $event is Laravel's WorkerStopping, which gives a reason since version 13. */
    public function stopping(object $event): void
    {
        $reason = $event->reason ?? null;
        $status = (int) ($event->status ?? 0);
        $this->stop(match (true) {
            $reason instanceof \BackedEnum => (string) $reason->value,
            $this->timedOut => 'timed_out',
            $status === 12 => 'memory',
            $status === 0 && ! empty($event->workerOptions->stopWhenEmpty) => 'empty',
            default => null,
        });
    }

    /** PHP is shutting down. After a fatal error or exit() Laravel announces nothing. */
    public function shutdown(?array $lastError): void
    {
        $this->stop(str_starts_with((string) ($lastError['message'] ?? ''), 'Allowed memory size') ? 'memory_limit' : 'crashed');
    }

    private function stop(?string $reason): void
    {
        if ($this->worker === null) {
            return;
        }
        $this->job = null;
        $this->report('stopped', $reason);
        $this->worker = null; // PHP's shutdown follows a clean stop too
    }

    private function readOptions(?object $options): void
    {
        if ($this->enforcesTimeouts && is_numeric($options?->timeout ?? null)) {
            $this->timeout = max(0, (int) $options->timeout);
        }
    }

    private function since(): float
    {
        return ($this->clock)() - $this->sentAt;
    }

    private function due(): bool
    {
        return $this->since() >= self::EVERY;
    }

    private function report(?string $state = null, ?string $reason = null): void
    {
        if ($this->worker['queues'] === []) {
            return;
        }
        $now = ($this->clock)();
        $this->sentAt = $now;
        $this->sentBusy = $this->job !== null;
        $item = $this->worker + [
            'timestamp' => self::timestamp($now),
            'state' => $state ?? ($this->job === null ? 'idle' : 'busy'),
            'memory' => memory_get_usage(true), // what --memory is compared with
            'jobs' => $this->jobs,
        ];
        if ($reason !== null && preg_match('/^[a-z_]{1,40}$/', $reason)) {
            $item['reason'] = $reason;
        }
        if ($this->job !== null) {
            $item['job'] = $this->job['name'];
            $item['job_started_at'] = self::timestamp($this->job['started']);
            if ($this->job['timeout'] !== null) {
                $item['timeout'] = $this->job['timeout'];
            }
        }
        ($this->send)($item);
    }

    private static function timestamp(float $at): string
    {
        $ms = (int) round($at * 1000);

        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
    }
}
