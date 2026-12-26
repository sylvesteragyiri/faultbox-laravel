<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\Uuid;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\TimeoutExceededException;

/**
 * Records every attempt of every queue job a worker runs, successful ones
 * included, for the Jobs page (M10): which job, how it ended, how long it
 * ran and how long it waited in the queue.
 *
 * Outcomes:
 *  - succeeded: the job returned normally;
 *  - released: it threw (or called $this->release()) and will run again;
 *  - failed: it won't run again (retries used up, or $this->fail());
 *  - timed_out: it ran past its timeout.
 *
 * Runs are buffered and go out with the telemetry batch only when due:
 * every `interval` seconds, once 500 are waiting, or when the worker stops.
 * Never one HTTP call per job. Only class names and counters are sent, and
 * for some slow and unsuccessful runs what they spent their time on
 * (BreakdownMonitor): never the payload, constructor arguments, models or tags.
 *
 * Jobs on the sync queue run inside the request that dispatched them and
 * aren't counted: they're not worker jobs.
 */
final class JobRunMonitor
{
    /** The server's limit per list in one telemetry batch, and the flush trigger. */
    public const BATCH = 500;

    /** Buffered runs kept at most when deliveries can't keep up; the rest are dropped. */
    private const MAX_BUFFERED = 2000;

    /** Breakdowns per send, in all and per job class. */
    private const MAX_BREAKDOWNS = 50;

    private const BREAKDOWNS_PER_JOB = 5;

    /** Payload keys the SDK adds when a job is dispatched. */
    public const DISPATCHED_AT = 'faultbox_dispatched_at';

    public const CORRELATION_ID = 'faultbox_correlation_id';

    /** Laravel's wrappers, and what they wrap. */
    private const KINDS = [
        'Illuminate\Notifications\SendQueuedNotifications' => 'notification',
        'Illuminate\Mail\SendQueuedMailable' => 'mail',
        'Illuminate\Events\CallQueuedListener' => 'listener',
        'Illuminate\Broadcasting\BroadcastEvent' => 'broadcast',
    ];

    /** @var array<int, array{item: array, started: int|float}> running attempts, keyed by spl_object_id($job) */
    private array $running = [];

    /** @var list<array> */
    private array $items = [];

    /** @var array<string, int> buffered breakdowns by job class */
    private array $breakdowns = [];

    private int $dropped = 0;

    /** When the oldest buffered run finished, by the clock; null when none is buffered. */
    private ?float $oldest = null;

    /**
     * @param \Closure(): float $clock decides when buffered runs are due
     * @param int $slowMs a successful run from this long gets a breakdown
     */
    public function __construct(
        private readonly float $interval,
        private readonly \Closure $clock,
        private readonly int $slowMs = 1000,
        private readonly ?BreakdownMonitor $breakdown = null,
    ) {
    }

    public function start(Job $job): void
    {
        if ($job instanceof SyncJob) {
            return;
        }
        $payload = $job->payload();
        $command = $payload['data']['commandName'] ?? null;
        $now = microtime(true); // wall time, like the dispatch stamp; the clock only paces flushes
        $maxTries = $job->maxTries();
        $attempt = max(1, (int) $job->attempts());

        $item = [
            'id' => Uuid::v7(),
            'attempt' => $attempt,
            'job' => self::jobName($job, is_string($command) ? $command : null),
            'kind' => self::KINDS[$command] ?? 'job',
            'queue' => (string) $job->getQueue(),
            'connection' => (string) $job->getConnectionName(),
            'started_at' => self::timestamp($now),
        ];
        if (is_string($uuid = $job->uuid()) && $uuid !== '') {
            $item['uuid'] = $uuid;
        }
        // The same ID a failed job is reported with, so the two link up.
        $jobId = (string) ($job->getJobId() ?? $job->uuid() ?? '');
        if ($jobId !== '' && strlen($jobId) <= 64) {
            $item['job_id'] = $jobId;
        }
        if (is_numeric($maxTries)) {
            $item['max_tries'] = (int) $maxTries;
        }
        // A retry is re-queued with the first dispatch's payload, so only the
        // first attempt's wait is the time it spent in the queue.
        $dispatched = $payload[self::DISPATCHED_AT] ?? null;
        if ($attempt === 1 && is_numeric($dispatched)) {
            $item['wait_ms'] = max(0, (int) round(($now - (float) $dispatched) * 1000));
        }
        $correlation = $payload[self::CORRELATION_ID] ?? null;
        if (is_string($correlation) && $correlation !== '') {
            $item['correlation_id'] = substr($correlation, 0, 200);
        }
        if (is_string($c = $payload['data']['command'] ?? null) && preg_match('/s:7:"batchId";s:\d+:"([0-9a-f-]{36})"/', $c, $m)) {
            $item['batch_id'] = $m[1];
        }

        $this->running[spl_object_id($job)] = ['item' => $item, 'started' => hrtime(true)];
        $this->breakdown?->jobStarted($job);
    }

    /** The ID of the attempt that is running, which its slow queries and calls are reported with. */
    public function currentId(): ?string
    {
        $run = end($this->running);

        return $run === false ? null : $run['item']['id'];
    }

    /** The attempt ended; a later call for the same attempt is ignored. */
    public function finish(Job $job, string $outcome): void
    {
        $id = spl_object_id($job);
        if (! isset($this->running[$id])) {
            return;
        }
        $run = $this->running[$id];
        unset($this->running[$id]);
        $breakdown = $this->breakdown?->jobEnded($job, $outcome === 'timed_out');
        if (count($this->items) >= self::MAX_BUFFERED) {
            $this->dropped++;

            return;
        }
        $run['item']['outcome'] = $outcome;
        $run['item']['duration_ms'] = intdiv((int) (hrtime(true) - $run['started']), 1_000_000);
        $name = $run['item']['job'];
        if ($breakdown !== null && ($outcome !== 'succeeded' || $run['item']['duration_ms'] >= $this->slowMs)
            && ($this->breakdowns[$name] ?? 0) < self::BREAKDOWNS_PER_JOB && array_sum($this->breakdowns) < self::MAX_BREAKDOWNS) {
            $this->breakdowns[$name] = ($this->breakdowns[$name] ?? 0) + 1;
            $run['item']['breakdown'] = $breakdown;
        }
        $this->items[] = $run['item'];
        $this->oldest ??= ($this->clock)();
    }

    /** The outcome of an attempt that threw. */
    public static function outcomeOf(Job $job, ?\Throwable $e = null): string
    {
        if ($e instanceof TimeoutExceededException) {
            return 'timed_out';
        }

        return $job->hasFailed() ? 'failed' : 'released';
    }

    /** The outcome of an attempt that returned normally. */
    public static function outcomeOfProcessed(Job $job): string
    {
        return match (true) {
            $job->hasFailed() => 'failed',
            $job->isReleased() => 'released',
            default => 'succeeded',
        };
    }

    /**
     * A worker stopped mid-job (killed, or the process is ending): those
     * attempts never finished, so they're not reported.
     */
    public function abandonRunning(): void
    {
        $this->running = [];
        $this->breakdown?->reset();
    }

    /**
     * Finished runs to send now: all of them when $force is set, when the
     * oldest has waited the interval or when a batch is full; otherwise none.
     *
     * @return list<array>
     */
    public function drainDue(bool $force = false): array
    {
        if ($this->items === []) {
            return [];
        }
        if (! $force && count($this->items) < self::BATCH && ($this->clock)() - $this->oldest < $this->interval) {
            return [];
        }
        $items = $this->items;
        $this->items = $this->breakdowns = [];
        $this->oldest = null;

        return $items;
    }

    public function buffered(): int
    {
        return count($this->items);
    }

    public function dropped(): int
    {
        return $this->dropped;
    }

    /**
     * The job's display name: the notification, mailable or listener class
     * rather than Laravel's wrapper. Closures are all "Closure". Anything
     * that isn't a class name (a custom displayName() can return free text)
     * falls back to the job's class, so no free text is ever sent.
     *
     * @internal
     */
    public static function jobName(Job $job, ?string $command): string
    {
        if ($command === 'Illuminate\Queue\CallQueuedClosure') {
            return 'Closure';
        }
        foreach ([$job->resolveName(), $command] as $name) {
            if (is_string($name) && strlen($name) <= 255 && preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*$/', $name)) {
                return ltrim($name, '\\');
            }
        }

        return 'UnknownJob';
    }

    private static function timestamp(float $at): string
    {
        return \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $at), new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
