<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\CircuitBreaker;
use Faultbox\Laravel\Transport\FakeTransport;
use Faultbox\Laravel\Transport\Response;
use Faultbox\Laravel\Transport\Transport;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Faultbox client. Everything public here is safe to call anywhere: it
 * never throws, and a tracker outage can't fail a request or a job (PRD §5).
 */
class Client
{
    public const EVENTS_PATH = '/api/v1/events';

    public const QUEUE_PATH = '/api/v1/queue-failures';

    public const TELEMETRY_PATH = '/api/v1/telemetry';

    /** @deprecated The first telemetry endpoint; TELEMETRY_PATH accepts the same body. */
    public const NOTIFICATIONS_PATH = '/api/v1/notifications';

    /** The server's limit per list in one telemetry batch. */
    private const MAX_PER_LIST = 500;

    /** Octane items per list in one batch, which keeps it well under the server's size limit. */
    private const MAX_WORKERS = 200;

    /** Statements in one batch, and the size of those and of the lists beside them. */
    private const MAX_QUERIES = 250;

    private const MAX_QUERY_BYTES = 100 << 10;

    private const MAX_QUERY_DETAIL_BYTES = 40 << 10;

    /** Routes in one batch, and their size: the server takes 256 KB in all. */
    private const MAX_ROUTES = 250;

    private const MAX_ROUTE_BYTES = 120 << 10;

    /** The lists beside them. Examples with a breakdown can take a few KB each. */
    private const MAX_REQUEST_MINUTE_BYTES = 40 << 10;

    private const MAX_REQUEST_SAMPLE_BYTES = 80 << 10;

    private const MAX_JOB_BYTES = 200 << 10;

    /** @var list<array{path: string, payload: array}> */
    private array $buffer = [];

    /** Exceptions already reported, so report() + captureException() send once. */
    private \WeakMap $reported;

    /** Exceptions the queue worker will also pass to the exception handler. */
    private \WeakMap $jobExceptions;

    private bool $deferred;

    private bool $sending = false;

    private ?Response $lastResponse = null;

    /**
     * Octane: the context, user and correlation ID as they were before the
     * first request, restored at the start and end of every request so
     * nothing leaks from one request to the next in a long-lived worker.
     */
    private ?array $bootState = null;

    /**
     * A failed delivery that took at least this long (seconds) was a timeout
     * or an unreachable host, so retrying would only cost the same again.
     */
    private const SLOW_FAILURE = 0.5;

    private CircuitBreaker $breaker;

    /** @var \Closure(): float */
    private \Closure $clock;

    private int $droppedByBudget = 0;

    /** Records Laravel notifications; null when notification monitoring is off. */
    private ?NotificationMonitor $notifications = null;

    /** Records mail sent directly; null when mail monitoring is off. */
    private ?MailMonitor $mails = null;

    /** Records artisan commands; null when command monitoring is off. */
    private ?CommandMonitor $commands = null;

    /** Records scheduled tasks; null when schedule monitoring is off. */
    private ?ScheduleMonitor $schedule = null;

    /** Counts cache operations; null when cache monitoring is off. */
    private ?CacheMonitor $cache = null;

    /** Pools cache totals across processes, so they go out once a minute. */
    private ?Support\CachePool $cachePool = null;

    private int $droppedCache = 0;

    /** Counts calls to other services; null when outgoing monitoring is off. */
    private ?OutgoingMonitor $outgoing = null;

    /** Pools outgoing totals across processes, like the cache's. */
    private ?Support\OutgoingPool $outgoingPool = null;

    private int $droppedOutgoing = 0;

    /** Counts the requests the app answers; null when request monitoring is off. */
    private ?RequestMonitor $requests = null;

    /** Pools noted requests across processes. */
    private ?Support\RequestPool $requestPool = null;

    private int $droppedRequests = 0;

    /** Counts database queries; null when query monitoring is off. */
    private ?QueryMonitor $queries = null;

    /** Pools noted queries across processes. */
    private ?Support\QueryPool $queryPool = null;

    private int $droppedQueries = 0;

    /** Adds up what the current request or job spends its time on; null when that's off. */
    private ?BreakdownMonitor $breakdown = null;

    /** Whether this process has answered a request without Octane before. */
    private bool $answered = false;

    /** Records queue job runs; null when job-run monitoring is off. */
    private ?JobRunMonitor $jobRuns = null;

    /** Counts the jobs waiting in the app's queues; null when that's off. */
    private ?QueueSizeMonitor $queueSizes = null;

    private ?QueueWorkerMonitor $queueWorkers = null;

    /** Follows this Octane worker; null when Octane monitoring is off. */
    private ?OctaneMonitor $octane = null;

    private ?Support\OctaneStore $octaneStore = null;

    /** Set during flushAll(): send buffered job runs, and pool noted requests and queries, even if they aren't due. */
    private bool $forceJobRuns = false;

    public function __construct(
        private readonly Application $app,
        private readonly EventFactory $events,
        private Transport $transport,
        private bool $enabled,
        private readonly array $config,
        ?CircuitBreaker $breaker = null,
    ) {
        $this->breaker = $breaker ?? new CircuitBreaker((float) ($config['circuit_breaker']['cooldown'] ?? 60));
        $this->clock = static fn (): float => microtime(true);
        if ($enabled) {
            $this->startMonitors();
        }
        $this->reported = new \WeakMap();
        $this->jobExceptions = new \WeakMap();
        // In a web request, send after the response; elsewhere, send at once.
        $this->deferred = ! $app->runningInConsole();
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Report an exception. Returns the event ID, or null if nothing was sent.
     */
    public function captureException(\Throwable $e, array $context = []): ?string
    {
        return $this->guard(function () use ($e, $context) {
            if (! $this->enabled || isset($this->reported[$e]) || $this->ignored($e)) {
                return null;
            }
            $this->reported[$e] = true;
            $payload = $this->events->exception($e, $context);
            $this->send(self::EVENTS_PATH, $payload);

            return $payload['event_id'];
        });
    }

    /**
     * Report a message, e.g. Faultbox::captureMessage('Payment reconciliation failed', 'error').
     */
    public function captureMessage(string $message, string $level = 'info', array $context = []): ?string
    {
        return $this->guard(function () use ($message, $level, $context) {
            if (! $this->enabled) {
                return null;
            }
            $level = strtolower($level);
            if (! in_array($level, ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'], true)) {
                $level = 'info';
            }
            $payload = $this->events->message($message, $level, $context);
            $this->send(self::EVENTS_PATH, $payload);

            return $payload['event_id'];
        });
    }

    /**
     * Called by the exception handler for every reported exception.
     */
    public function reportFromHandler(\Throwable $e): void
    {
        $this->guard(fn () => $this->noteException($e));
        if (isset($this->jobExceptions[$e]) && empty($this->config['queue']['report_job_exceptions'])) {
            return; // already reported as a queue failure (or a retried attempt)
        }
        $this->captureException($e);
    }

    /** Merge data into the context sent with every following event. */
    public function setContext(array $context): void
    {
        $this->guard(fn () => $this->events->setContext($context));
    }

    /** Override the user context, e.g. ['id' => '42']. Pass null to reset. */
    public function setUser(?array $user): void
    {
        $this->guard(fn () => $this->events->setUser($user));
    }

    public function clearContext(): void
    {
        $this->guard(fn () => $this->events->clearContext());
    }

    /**
     * Send buffered events now. Runs automatically after each request, after
     * each queue job, and at shutdown. Never spends more than the flush
     * budget: whatever is left when it runs out is dropped.
     */
    public function flush(): void
    {
        $this->guard(function () {
            // Notifications, mail and commands go out in the same flush, as
            // telemetry batches.
            foreach ($this->telemetryBatches() as $batch) {
                $this->buffer[] = ['path' => self::TELEMETRY_PATH, 'payload' => $batch];
            }
            $buffer = $this->buffer;
            $this->buffer = [];
            $budget = (float) ($this->config['flush_budget'] ?? 3.0);
            $deadline = ($this->clock)() + $budget;
            foreach ($buffer as $i => $item) {
                if ($budget > 0 && ($this->clock)() >= $deadline) {
                    $this->droppedByBudget += count($buffer) - $i;
                    break;
                }
                $this->deliver($item['path'], $item['payload']);
            }
        });
    }

    /**
     * Send everything buffered now, job runs included even when they aren't
     * due yet. Runs when a queue worker stops and at shutdown.
     */
    public function flushAll(): void
    {
        $this->forceJobRuns = true;
        $this->guard(fn () => $this->queries?->endAll());
        try {
            $this->flush();
        } finally {
            $this->forceJobRuns = false;
        }
    }

    /**
     * Delivery health in this process: whether the circuit breaker is open,
     * until when, and how many events were dropped to protect the app.
     *
     * @return array{breaker_open: bool, paused_until: ?float, dropped_by_breaker: int, dropped_by_budget: int, dropped_notifications: int, dropped_mails: int, dropped_commands: int, dropped_scheduled_runs: int, dropped_cache: int, dropped_job_runs: int, dropped_outgoing: int, dropped_requests: int, dropped_queries: int}
     */
    public function stats(): array
    {
        return [
            'breaker_open' => $this->breaker->isOpen(),
            'paused_until' => $this->breaker->openUntil(),
            'dropped_by_breaker' => $this->breaker->dropped(),
            'dropped_by_budget' => $this->droppedByBudget,
            'dropped_notifications' => $this->notifications?->dropped() ?? 0,
            'dropped_mails' => $this->mails?->dropped() ?? 0,
            'dropped_commands' => $this->commands?->dropped() ?? 0,
            'dropped_scheduled_runs' => $this->schedule?->dropped() ?? 0,
            'dropped_cache' => $this->droppedCache,
            'dropped_job_runs' => $this->jobRuns?->dropped() ?? 0,
            'dropped_outgoing' => $this->droppedOutgoing,
            'dropped_requests' => $this->droppedRequests,
            'dropped_queries' => $this->droppedQueries,
        ];
    }

    /** An exception was reported: the monitors attribute it to whatever it broke. */
    private function noteException(\Throwable $e): void
    {
        $this->notifications?->noteException($e);
        $this->mails?->noteException($e);
        $this->commands?->noteException($e);
    }

    /** @internal The notification monitor, or null when notification monitoring is off. */
    public function notifications(): ?NotificationMonitor
    {
        return $this->notifications;
    }

    /** @internal The mail monitor, or null when mail monitoring is off. */
    public function mails(): ?MailMonitor
    {
        return $this->mails;
    }

    /** @internal The command monitor, or null when command monitoring is off. */
    public function commands(): ?CommandMonitor
    {
        return $this->commands;
    }

    /** @internal The schedule monitor, or null when schedule monitoring is off. */
    public function schedule(): ?ScheduleMonitor
    {
        return $this->schedule;
    }

    /** @internal The queue-size monitor, or null when queue sizes are off. */
    public function queueSizes(): ?QueueSizeMonitor
    {
        return $this->queueSizes;
    }

    /** @internal The queue-worker monitor, or null when worker reports are off. */
    public function queueWorkers(): ?QueueWorkerMonitor
    {
        return $this->queueWorkers;
    }

    /** @internal The job-run monitor, or null when job-run monitoring is off. */
    public function jobRuns(): ?JobRunMonitor
    {
        return $this->jobRuns;
    }

    /** @internal The cache monitor, or null when cache monitoring is off. */
    public function cache(): ?CacheMonitor
    {
        return $this->cache;
    }

    /** @internal The outgoing-call monitor, or null when outgoing monitoring is off. */
    public function outgoing(): ?OutgoingMonitor
    {
        return $this->outgoing;
    }

    /** @internal The request monitor, or null when request monitoring is off. */
    public function requests(): ?RequestMonitor
    {
        return $this->requests;
    }

    /** @internal The query monitor, or null when query monitoring is off. */
    public function queries(): ?QueryMonitor
    {
        return $this->queries;
    }

    /** @internal The breakdown monitor, or null when breakdowns are off. */
    public function breakdown(): ?BreakdownMonitor
    {
        return $this->breakdown;
    }

    /** What a slow query or call is reported with: the ID of the request, or of the job run, it was part of. */
    private function executionId(): ?string
    {
        return $this->jobRuns?->currentId() ?? $this->events->currentCorrelationId();
    }

    /** @internal The app has a response to a request. */
    public function requestHandled(Request $request, int $status): void
    {
        $this->requests?->handled($request, $status, $this->requestStart(...));
    }

    /**
     * When the current request started, outside Octane. LARAVEL_START is
     * when the process did, so it's only right for its first request.
     */
    private function requestStart(): float
    {
        $first = ! $this->answered;
        $this->answered = true;
        if ($first && defined('LARAVEL_START') && ! $this->app->runningInConsole()) {
            return (float) LARAVEL_START;
        }
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $started = method_exists($kernel, 'requestStartedAt') ? $kernel->requestStartedAt() : null;

        return $started === null ? ($this->clock)() : (float) $started->format('U.u');
    }

    /** @internal The Octane worker monitor, or null when Octane monitoring is off. */
    public function octane(): ?OctaneMonitor
    {
        return $this->octane;
    }

    /**
     * @internal Sends one report about every Octane worker (faultbox:flush).
     * Returns how many workers it covers, or null when monitoring is off.
     */
    public function reportOctane(): ?int
    {
        if ($this->octaneStore === null) {
            return null;
        }

        return $this->guard(function (): int {
            $watchdog = new OctaneWatchdog($this->octaneStore);
            $report = $watchdog->report(($this->clock)());
            if ($report === null) {
                return 0;
            }
            $delivered = true;
            $count = max(1, ...array_map(static fn (array $list) => (int) ceil(count($list) / self::MAX_WORKERS), array_values($report)));
            for ($i = 0; $i < $count; $i++) {
                $part = array_filter(array_map(static fn (array $list) => array_slice($list, $i * self::MAX_WORKERS, self::MAX_WORKERS), $report));
                $this->deliver(self::TELEMETRY_PATH, $this->batch() + ['octane' => $part]);
                $status = $this->lastResponse?->status ?? 0;
                // A refused report would be refused again, so it isn't repeated.
                $delivered = $delivered && ($this->lastResponse?->accepted() || ($status >= 400 && $status < 500 && $status !== 429));
            }
            if ($delivered) {
                $watchdog->delivered();
            }

            return count($report['workers']);
        }) ?? 0;
    }

    /**
     * A server-sent events response that ends by itself: it sends heartbeats,
     * notices when the browser has gone, and stops after its lifetime (the
     * browser reconnects). $poll returns the next message (a string, or an
     * array sent as JSON), null when there is none yet, or false to end.
     *
     *     return Faultbox::stream(fn () => $feed->next(), lifetime: 120);
     *
     * @param callable(): (string|array|false|null) $poll
     * @param float $interval seconds between polls while there is no message
     * @param float $heartbeat seconds without a message before a heartbeat
     * @param float $lifetime seconds before the stream ends; 0 for no limit
     */
    public function stream(callable $poll, float $interval = 1.0, float $heartbeat = 15.0, float $lifetime = 300.0): StreamedResponse
    {
        return EventStream::response($poll, fn (string $reason) => $this->octane?->streamEnded($reason), $interval, $heartbeat, $lifetime);
    }

    /**
     * Reports how many jobs wait in the app's queues (faultbox:flush, once a
     * minute). Returns how many queues, or null when that's turned off.
     */
    public function reportQueueSizes(): ?int
    {
        if ($this->queueSizes === null) {
            return null;
        }

        return $this->guard(function (): int {
            $items = $this->queueSizes->report();
            if ($items !== []) {
                $this->deliver(self::TELEMETRY_PATH, $this->batch() + ['queue_sizes' => $items]);
            }

            return count($items);
        }) ?? 0;
    }

    /** What every telemetry batch starts with. */
    private function batch(): array
    {
        $batch = ['batch_id' => Support\Uuid::v7(), 'environment' => $this->events->batchEnvironment()];
        $release = $this->events->batchRelease();

        return $release === '' ? $batch : $batch + ['release' => $release];
    }

    /**
     * @internal Settles the monitors and returns the telemetry batches to
     * send: usually one, more only when a list passes the server's limit.
     * Cache, outgoing-call, request and query totals are pooled across processes and
     * only included when their pool is due; job runs are included when due (JobRunMonitor::drainDue).
     *
     * @return list<array>
     */
    public function telemetryBatches(bool $forceJobRuns = false): array
    {
        [$outgoing, $outgoingSamples] = $this->outgoingItems();
        $lists = [
            'notifications' => array_chunk($this->notifications?->drainItems() ?? [], self::MAX_PER_LIST),
            'mails' => array_chunk($this->mails?->drainItems() ?? [], self::MAX_PER_LIST),
            'commands' => array_chunk($this->commands?->drainItems() ?? [], self::MAX_PER_LIST),
            'scheduled_tasks' => array_chunk($this->schedule?->drainTasks() ?? [], self::MAX_PER_LIST),
            'scheduled_runs' => array_chunk($this->schedule?->drainRuns() ?? [], self::MAX_PER_LIST),
            'cache' => array_chunk($this->cacheItems(), self::MAX_PER_LIST),
            'jobs' => self::chunkBySize($this->jobRuns?->drainDue($forceJobRuns || $this->forceJobRuns) ?? [], self::MAX_PER_LIST, self::MAX_JOB_BYTES),
            'outgoing' => array_chunk($outgoing, self::MAX_PER_LIST),
            'outgoing_samples' => array_chunk($outgoingSamples, self::MAX_PER_LIST),
        ];
        $count = max(array_map('count', $lists));
        $batches = [];
        for ($i = 0; $i < $count; $i++) {
            $batch = $this->batch();
            foreach ($lists as $name => $chunks) {
                if (isset($chunks[$i])) {
                    $batch[$name] = $chunks[$i];
                }
            }
            $batches[] = $batch;
        }

        $force = $forceJobRuns || $this->forceJobRuns;

        return [...$batches, ...$this->requestBatches($force), ...$this->queryBatches($force)];
    }

    /**
     * Request totals and examples, in batches of their own: a full list of
     * routes takes up half the server's size limit.
     *
     * @return list<array>
     */
    private function requestBatches(bool $force): array
    {
        $notes = $this->requests?->drain($force) ?? [];
        if ($notes === [] || $this->requestPool === null) {
            return [];
        }
        $now = ($this->clock)();
        try {
            [$routes, $minutes, $samples] = RequestMonitor::items($this->requestPool->add($notes, $now), $now);
        } catch (\RuntimeException) {
            $this->droppedRequests += count($notes);

            return [];
        }

        return $this->batches([
            'requests' => self::chunkBySize($routes, self::MAX_ROUTES, self::MAX_ROUTE_BYTES),
            'request_minutes' => self::chunkBySize($minutes, self::MAX_PER_LIST, self::MAX_REQUEST_MINUTE_BYTES),
            'request_samples' => self::chunkBySize($samples, self::MAX_PER_LIST, self::MAX_REQUEST_SAMPLE_BYTES),
        ]);
    }

    /**
     * Query totals and examples, also in batches of their own.
     *
     * @return list<array>
     */
    private function queryBatches(bool $force): array
    {
        [$shapes, $notes] = $this->queries?->drain($force) ?? [[], []];
        if ($notes === [] || $this->queryPool === null) {
            return [];
        }
        $now = ($this->clock)();
        try {
            [$queries, $minutes, $sources, $samples] = QueryMonitor::items($this->queryPool->add($shapes, $notes, $now), $now);
        } catch (\RuntimeException) {
            $this->droppedQueries += array_sum(array_map(static fn (array $note) => $note[0] === 'e' ? $note[4] : 0, $notes));

            return [];
        }

        return $this->batches([
            'queries' => self::chunkBySize($queries, self::MAX_QUERIES, self::MAX_QUERY_BYTES),
            'query_minutes' => self::chunkBySize($minutes, self::MAX_PER_LIST, self::MAX_QUERY_DETAIL_BYTES),
            'query_sources' => self::chunkBySize($sources, self::MAX_PER_LIST, self::MAX_QUERY_DETAIL_BYTES),
            'query_samples' => self::chunkBySize($samples, self::MAX_PER_LIST, self::MAX_QUERY_DETAIL_BYTES),
        ]);
    }

    /**
     * One batch with the first chunk of each list, one with the second, and so on.
     *
     * @param  array<string, list<list<array>>>  $lists
     * @return list<array>
     */
    private function batches(array $lists): array
    {
        $batches = [];
        for ($i = 0, $count = max(array_map('count', $lists)); $i < $count; $i++) {
            $batches[] = $this->batch() + array_filter(array_map(static fn (array $chunks) => $chunks[$i] ?? [], $lists));
        }

        return $batches;
    }

    /** Splits a list into chunks of at most $max items and about $bytes of JSON. */
    private static function chunkBySize(array $items, int $max, int $bytes): array
    {
        $chunks = $chunk = [];
        $size = 0;
        foreach ($items as $item) {
            $length = strlen((string) json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) + 1;
            if ($chunk !== [] && (count($chunk) >= $max || $size + $length > $bytes)) {
                $chunks[] = $chunk;
                [$chunk, $size] = [[], 0];
            }
            $chunk[] = $item;
            $size += $length;
        }

        return $chunk === [] ? $chunks : [...$chunks, $chunk];
    }

    private function startMonitors(): void
    {
        $config = $this->config;
        $monitorsQueries = (bool) ($config['queries']['enabled'] ?? true);
        $monitorsCalls = (bool) ($config['outgoing']['enabled'] ?? true);
        $this->breakdown = ($config['breakdown']['enabled'] ?? true) && ($monitorsQueries || $monitorsCalls)
            ? new BreakdownMonitor($monitorsQueries, $monitorsCalls, $this->app->runningInConsole(), $this->app->basePath())
            : null;
        $this->notifications = ($config['notifications']['enabled'] ?? true) ? new NotificationMonitor($this->events) : null;
        $this->mails = ($config['mail']['enabled'] ?? true) ? new MailMonitor($this->events) : null;
        $this->commands = ($config['commands']['enabled'] ?? true)
            ? new CommandMonitor((array) ($config['commands']['ignore'] ?? CommandMonitor::DEFAULT_IGNORE))
            : null;
        $this->schedule = ($config['schedule']['enabled'] ?? true)
            ? new ScheduleMonitor(
                fn () => $this->app->make(\Illuminate\Console\Scheduling\Schedule::class),
                array_values(array_filter((array) ($config['schedule']['ignore'] ?? ScheduleMonitor::DEFAULT_IGNORE), 'is_string')),
                (string) $this->app->make('config')->get('app.timezone', 'UTC'),
                $this->poolPath('schedule'),
            )
            : null;
        $queue = $config['queue'] ?? [];
        $this->jobRuns = (($queue['enabled'] ?? true) && ($queue['job_runs']['enabled'] ?? true))
            ? new JobRunMonitor(
                (float) ($queue['job_runs']['interval'] ?? 60),
                fn (): float => ($this->clock)(),
                max(0, (int) ($queue['job_runs']['slow_ms'] ?? 1000)),
                $this->breakdown,
            )
            : null;
        $this->queueSizes = (($queue['enabled'] ?? true) && ($queue['sizes']['enabled'] ?? true))
            ? new QueueSizeMonitor(
                $this->app,
                self::names($queue['sizes']['queues'] ?? []),
                // The store itself and not the repository, so it fires no cache events.
                fn () => $this->app->make('cache')->store(($queue['sizes']['store'] ?? null) ?: null)->getStore(),
                'faultbox:queues:' . $this->shareKey() . ':',
                fn (): float => ($this->clock)(),
            )
            : null;
        $this->queueWorkers = (($queue['enabled'] ?? true) && ($queue['workers']['enabled'] ?? true))
            ? new QueueWorkerMonitor(
                fn (array $item) => $this->deliver(self::TELEMETRY_PATH, $this->batch() + ['queue_workers' => [$item]]),
                fn (): float => ($this->clock)(),
                extension_loaded('pcntl'),
            )
            : null;
        $this->cache = ($config['cache']['enabled'] ?? true)
            ? new CacheMonitor((array) ($config['cache']['ignore'] ?? CacheMonitor::DEFAULT_IGNORE))
            : null;
        if ($this->cache !== null) {
            $this->cachePool = new Support\CachePool(
                $this->poolPath('cache'),
                (float) ($config['cache']['interval'] ?? 60),
                CacheMonitor::OTHER,
            );
        }
        $outgoing = $config['outgoing'] ?? [];
        $this->outgoing = ($outgoing['enabled'] ?? true)
            ? new OutgoingMonitor(
                max(0, (int) ($outgoing['slow_ms'] ?? 1000)),
                array_values(array_filter((array) ($outgoing['ignore'] ?? []), 'is_string')),
                array_values(array_filter((array) ($outgoing['group'] ?? []), 'is_string')),
                fn (): float => ($this->clock)(),
                $this->executionId(...),
                $this->app->basePath(),
                $this->breakdown,
            )
            : null;
        $this->outgoingPool = $this->outgoing === null ? null
            : new Support\OutgoingPool($this->poolPath('outgoing'), (float) ($outgoing['interval'] ?? 60));
        $requests = $config['requests'] ?? [];
        $this->requests = ($requests['enabled'] ?? true)
            ? new RequestMonitor(
                max(0, (int) ($requests['slow_ms'] ?? 1000)),
                (float) ($requests['sample_rate'] ?? 0.01),
                array_values(array_filter((array) ($requests['ignore'] ?? RequestMonitor::DEFAULT_IGNORE), 'is_string')),
                fn (): float => ($this->clock)(),
                fn (): ?string => $this->events->currentCorrelationId(),
                $this->breakdown === null ? null : $this->breakdown->request(...),
            )
            : null;
        $this->requestPool = $this->requests === null ? null
            : new Support\RequestPool($this->poolPath('requests'), (float) ($requests['interval'] ?? 60));
        $queries = $config['queries'] ?? [];
        $this->queries = ($queries['enabled'] ?? true)
            ? new QueryMonitor(
                max(0, (int) ($queries['slow_ms'] ?? 100)),
                max(2, (int) ($queries['repeated_after'] ?? 10)),
                array_values(array_filter((array) ($queries['ignore'] ?? QueryMonitor::DEFAULT_IGNORE), 'is_string')),
                array_values(array_filter((array) ($requests['ignore'] ?? RequestMonitor::DEFAULT_IGNORE), 'is_string')),
                array_values(array_filter((array) ($config['commands']['ignore'] ?? CommandMonitor::DEFAULT_IGNORE), 'is_string')),
                $this->app->runningInConsole(),
                $this->app->basePath(),
                fn (): float => ($this->clock)(),
                $this->executionId(...),
                $this->breakdown,
            )
            : null;
        $this->queryPool = $this->queries === null ? null
            : new Support\QueryPool($this->poolPath('queries'), (float) ($queries['interval'] ?? 60));
        $octane = $config['octane'] ?? [];
        // Without Octane there are no workers to follow or report.
        $this->octaneStore = ($octane['enabled'] ?? true) && class_exists('Laravel\Octane\Events\WorkerStarting')
            ? $this->makeOctaneStore($octane)
            : null;
        $this->octane = $this->octaneStore === null ? null : new OctaneMonitor(
            $this->octaneStore,
            max(1.0, (float) ($octane['stuck_after'] ?? 30)),
            (array) ($octane['thresholds'] ?? []),
            (bool) ($config['send_user_id'] ?? true),
            fn (): float => ($this->clock)(),
        );
    }

    private function makeOctaneStore(array $octane): Support\OctaneStore
    {
        $store = (string) ($octane['store'] ?? '');
        if ($store !== '') {
            return new Support\CacheOctaneStore(
                $this->app->make('cache')->store($store)->getStore(),
                'faultbox:octane:' . $this->shareKey() . ':',
                Support\FileOctaneStore::defaultDirectory('copies-' . $this->shareKey()),
                fn (): float => ($this->clock)(),
            );
        }
        $path = (string) ($octane['path'] ?? '');

        return new Support\FileOctaneStore($path !== '' ? $path : Support\FileOctaneStore::defaultDirectory($this->shareKey()));
    }

    /** @return list<string> a list of names, or a comma-separated string of them */
    private static function names(mixed $names): array
    {
        $names = is_string($names) ? explode(',', $names) : (array) $names;

        return array_values(array_filter(array_map(static fn ($n) => is_string($n) ? trim($n) : '', $names), static fn (string $n) => $n !== ''));
    }

    /** What processes that report to the same project and environment have in common. */
    private function shareKey(): string
    {
        return md5(($this->config['dsn'] ?? '') . "\0" . ($this->config['api_key'] ?? '') . "\0" . $this->events->batchEnvironment());
    }

    private function poolPath(string $kind): string
    {
        $path = $this->config[$kind]['pool_path'] ?? null;

        return is_string($path) && $path !== ''
            ? $path
            : Support\FilePool::defaultPath($kind, $this->shareKey());
    }

    /** Cache totals to send now: the pool's contents when it's due. */
    private function cacheItems(): array
    {
        if ($this->cache === null || $this->cachePool === null) {
            return [];
        }
        $counts = $this->cache->drainCounts();
        if ($counts === []) {
            return [];
        }
        try {
            $due = $this->cachePool->add($counts, ($this->clock)());
        } catch (\RuntimeException) {
            $this->droppedCache += count($counts);

            return [];
        }
        $timestamp = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');

        return array_map(static fn (array $count) => ['timestamp' => $timestamp] + $count, $due);
    }

    /**
     * Outgoing-call totals and samples to send now: the pool's contents when
     * it's due. The pool is only opened when the app has called something.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function outgoingItems(): array
    {
        $new = $this->outgoing?->drain();
        if ($new === null || $new['totals'] === [] || $this->outgoingPool === null) {
            return [[], []];
        }
        $now = ($this->clock)();
        try {
            return OutgoingMonitor::items($this->outgoingPool->add($new, $now), $now);
        } catch (\RuntimeException) {
            $this->droppedOutgoing += count($new['totals']);

            return [[], []];
        }
    }

    /** @internal Replaces the circuit breaker (tests, and the service provider). */
    public function setBreaker(CircuitBreaker $breaker): void
    {
        $this->breaker = $breaker;
    }

    /** @internal Replaces the clock used for budgets and slow-failure detection (tests). */
    public function setClock(\Closure $clock): void
    {
        $this->clock = $clock;
    }

    /**
     * Replace the transport with a fake that records events. For tests:
     *
     *     $fake = Faultbox::fake();
     *     // ...
     *     $fake->assertExceptionSent(PaymentFailed::class);
     */
    public function fake(int|\Closure $respond = 202): FakeTransport
    {
        $fake = new FakeTransport($respond);
        $this->transport = $fake;
        $this->enabled = true;
        $this->deferred = false;
        $this->buffer = [];
        $this->startMonitors();
        // A fresh, process-local breaker: a fake must not be paused by an
        // outage recorded in a shared store, or leave one behind.
        $this->breaker = new CircuitBreaker((float) ($this->config['circuit_breaker']['cooldown'] ?? 60));

        return $fake;
    }

    public function transport(): Transport
    {
        return $this->transport;
    }

    public function setDeferred(bool $deferred): void
    {
        $this->deferred = $deferred;
    }

    /**
     * @internal Octane: a request starts in a long-lived worker. Resets the
     * per-request state, scopes lookups to the request's sandbox, and
     * buffers events until the response has been sent.
     */
    public function beginOctaneRequest(?Container $sandbox, ?Request $request): void
    {
        $this->guard(function () use ($sandbox, $request) {
            if ($this->bootState === null) {
                [$context, $user] = $this->events->snapshot();
                $this->bootState = [$context, $user, null];
            }
            $this->buffer = [];
            $this->notifications?->reset();
            $this->mails?->reset();
            $this->events->restore($this->bootState);
            $this->events->useScope($sandbox, $request);
            $this->deferred = true;
            $this->requests?->started();
            $this->queries?->requestStarted();
            $this->breakdown?->reset();
        });
    }

    /** @internal Octane: the response has been sent. Delivers the buffer and resets state. */
    public function endOctaneRequest(): void
    {
        $this->guard(function () {
            $this->requests?->ended();
            $this->queries?->requestEnded();
            $this->breakdown?->reset();
            $this->flush();
            if ($this->bootState !== null) {
                $this->events->restore($this->bootState);
            }
            $this->events->useScope(null, null);
        });
    }

    public function lastResponse(): ?Response
    {
        return $this->lastResponse;
    }

    /**
     * Send a payload synchronously and return the server's answer. Bypasses a
     * paused circuit breaker (faultbox:test uses it to check the setup), and
     * a success resumes sending.
     */
    public function sendNow(string $path, array $payload): Response
    {
        $this->deliver($path, $payload, force: true);

        return $this->lastResponse ?? new Response(0, error: 'not sent');
    }

    // ---- internal, used by QueueMonitor and EventFactory ----

    /** @internal */
    public function events(): EventFactory
    {
        return $this->events;
    }

    /** @internal Marks an exception the worker will pass to the handler again. */
    public function markJobException(\Throwable $e): void
    {
        $this->noteException($e);
        $this->jobExceptions[$e] = true;
    }

    /** @internal */
    public function sendQueueFailure(array $payload): void
    {
        $this->guard(function () use ($payload) {
            if ($this->enabled) {
                $this->send(self::QUEUE_PATH, $payload);
            }
        });
    }

    private function ignored(\Throwable $e): bool
    {
        foreach ($this->config['ignore_exceptions'] ?? [] as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function send(string $path, array $payload): void
    {
        if (! $this->deferred) {
            $this->deliver($path, $payload);

            return;
        }
        if (count($this->buffer) < (int) ($this->config['max_events_per_request'] ?? 50)) {
            $this->buffer[] = ['path' => $path, 'payload' => $payload];
        }
    }

    private function deliver(string $path, array $payload, bool $force = false): void
    {
        if ($this->sending) {
            return; // never report problems that happen while reporting
        }
        // Faultbox failed recently: don't spend another timeout finding out
        // it still does. The event is dropped and counted.
        if (! $force && ! $this->breaker->allows()) {
            $this->lastResponse = new Response(0, error: 'not sent: Faultbox failed recently, so sending is paused (circuit breaker)');

            return;
        }
        $this->sending = true;
        try {
            $retries = max(0, (int) ($this->config['retries'] ?? 1));
            for ($attempt = 0; ; $attempt++) {
                $started = ($this->clock)();
                $response = $this->transport->send($path, $payload);
                $elapsed = ($this->clock)() - $started;
                $this->lastResponse = $response;
                if ($response->accepted()) {
                    $this->breaker->success();

                    return;
                }
                if (! $response->retryable() || $attempt >= $retries) {
                    break;
                }
                // A slow network failure is a timeout or an unreachable host.
                // Retrying would hold the worker for the same time again.
                if ($response->status === 0 && $elapsed >= self::SLOW_FAILURE) {
                    break;
                }
                // Honour Retry-After, but never hold a worker for more than a second.
                usleep((int) (min(max($response->retryAfter ?? 0, 0.2), 1.0) * 1_000_000));
            }
            match (true) {
                // Rate limited: Faultbox is up, so pause only as long as it asks.
                $response->status === 429 => $this->breaker->failure(max(1.0, (float) ($response->retryAfter ?? 5))),
                // Unreachable, timing out or failing: pause for the cooldown.
                $response->status === 0 || $response->status >= 500 => $this->breaker->failure(),
                // It answered (401, 403, 422...): it's up; keep sending.
                default => $this->breaker->success(),
            };
        } finally {
            $this->sending = false;
        }
    }

    /**
     * Runs $fn and swallows anything it throws. A broken tracker must never
     * break the application.
     */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            if (! empty($this->config['debug'])) {
                error_log('[faultbox] ' . get_class($e) . ': ' . $e->getMessage());
            }

            return null;
        }
    }
}
