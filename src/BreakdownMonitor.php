<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\Breakdown;
use Faultbox\Laravel\Support\Origin;

/**
 * Adds up what each request and job spends its time on: its database queries
 * and its calls to other services. What is left is the app's own code. The
 * QueryMonitor and OutgoingMonitor report to it, so what they ignore is left
 * out here too.
 *
 * Nothing is sent from here. RequestMonitor and JobRunMonitor attach the
 * result to the few requests and runs they send one by one, and the rest is
 * thrown away.
 *
 * It holds statements without values, hosts, path patterns and lines of the
 * app: never bindings, URLs or arguments.
 */
final class BreakdownMonitor
{
    /** The slowest queries and calls sent, of each. */
    public const MAX_PARTS = 5;

    /** Different queries, and different calls, told apart in one request or job. */
    private const MAX_NAMES = 200;

    /** Longer statements are cut, so that a few of them stay a small payload. */
    private const MAX_SQL_BYTES = 1_000;

    /**
     * A statement's line is looked up once it took this long in all: walking
     * the stack costs too much for the fast ones, which don't explain a slow
     * request anyway.
     */
    private const ORIGIN_US = 5_000;

    private const MAX_ORIGINS = 20;

    private const MAX_SPANS = 200;

    /** @var list<Breakdown> what is running: a worker inside a request, for example */
    private array $running = [];

    /**
     * @param bool $queries whether queries are monitored; if not, that is said rather than sending 0
     * @param bool $calls likewise for calls to other services
     * @param bool $console whether this process runs commands and jobs, not requests
     * @param string $basePath the app's directory
     */
    public function __construct(
        private readonly bool $queries,
        private readonly bool $calls,
        private readonly bool $console,
        private readonly string $basePath,
    ) {
    }

    /** A request starts or has ended: nothing of it may count for the next one. */
    public function reset(): void
    {
        $this->running = [];
    }

    public function jobStarted(object $job): void
    {
        // A job still here never ended. In a worker, what came before a job is
        // the worker's own, looking for one.
        $last = end($this->running) ?: null;
        if ($last !== null && ($last->job !== null || $this->console)) {
            array_pop($this->running);
        }
        $this->running[] = new Breakdown($job);
    }

    /** What the job spent its time on, or null if it isn't running. */
    public function jobEnded(object $job, bool $timedOut = false): ?array
    {
        foreach ($this->running as $i => $breakdown) {
            if ($breakdown->job === $job) {
                array_splice($this->running, $i);
                if ($timedOut) {
                    self::closeOpen($breakdown);
                }

                return $this->result($breakdown);
            }
        }

        return null;
    }

    /** What the current request spent its time on so far, or null inside a job. */
    public function request(): ?array
    {
        $breakdown = end($this->running) ?: new Breakdown();

        return $breakdown->job === null ? $this->result($breakdown) : null;
    }

    private function current(): Breakdown
    {
        if ($this->running === []) {
            $this->running[] = new Breakdown();
        }

        return $this->running[array_key_last($this->running)];
    }

    public function query(string $connection, string $shape, int $us): void
    {
        $breakdown = $this->current();
        $breakdown->queries++;
        $breakdown->queryUs += $us;
        $key = $connection . "\0" . $shape;
        if (! isset($breakdown->byQuery[$key]) && count($breakdown->byQuery) >= self::MAX_NAMES) {
            return; // still in the total
        }
        $entry = &$breakdown->byQuery[$key];
        $entry ??= [0, 0, null, (int) hrtime(true) - $us * 1000]; // it has just ended
        $entry[0]++;
        $entry[1] += $us;
        if ($entry[2] === null && $entry[1] >= self::ORIGIN_US && $breakdown->origins < self::MAX_ORIGINS) {
            $breakdown->origins++;
            $entry[2] = Origin::find($this->basePath);
        }
    }

    /**
     * A call starts. Only the last one is remembered, for a job that times
     * out while it waits for an answer.
     */
    public function callStarted(object $psr, int $start, string $method, string $host, string $path, ?string $origin): void
    {
        $this->current()->open = [\WeakReference::create($psr), $start, "$method $host $path", $origin];
    }

    /** @param int $start when it started (hrtime) */
    public function call(object $psr, int $start, int $ms, string $method, string $host, string $path, ?string $origin, bool $failed): void
    {
        $breakdown = $this->current();
        if ($breakdown->open !== null && $breakdown->open[0]->get() === $psr) {
            $breakdown->open = null;
        }
        self::addCall($breakdown, $start, $ms, "$method $host $path", $origin, $failed);
    }

    private static function addCall(Breakdown $breakdown, int $start, int $ms, string $key, ?string $origin, bool $failed): void
    {
        $breakdown->calls++;
        $breakdown->spans[] = [$start, $start + $ms * 1_000_000];
        if (count($breakdown->spans) > self::MAX_SPANS) {
            $breakdown->spans = self::merged($breakdown->spans);
        }
        if (! isset($breakdown->byCall[$key]) && count($breakdown->byCall) >= self::MAX_NAMES) {
            return;
        }
        $entry = &$breakdown->byCall[$key];
        $entry ??= [0, 0, $origin, $start, 0];
        $entry[0]++;
        $entry[1] += $ms * 1000;
        $entry[3] = min($entry[3], $start); // in a pool, the first to start may end last
        $entry[4] += (int) $failed;
    }

    /** The job was stopped while it waited for this call. */
    private static function closeOpen(Breakdown $breakdown): void
    {
        if ($breakdown->open !== null && $breakdown->open[0]->get() !== null) {
            [, $start, $key, $origin] = $breakdown->open;
            self::addCall($breakdown, $start, intdiv((int) (hrtime(true) - $start), 1_000_000), $key, $origin, true);
        }
    }

    /**
     * Spans that overlap become one, so calls made at the same time (a pool)
     * don't add up to more time than went by.
     *
     * @param  list<array{0: int, 1: int}>  $spans
     * @return list<array{0: int, 1: int}>
     */
    private static function merged(array $spans): array
    {
        sort($spans);
        $merged = [];
        foreach ($spans as [$from, $to]) {
            $last = array_key_last($merged);
            if ($last !== null && $from <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $to);
            } else {
                $merged[] = [$from, $to];
            }
        }

        return $merged;
    }

    private function result(Breakdown $breakdown): array
    {
        $result = $parts = [];
        // Starts are counted from the first one, so that the steps can be put in order.
        $starts = array_merge(array_column($breakdown->byQuery, 3), array_column($breakdown->byCall, 3));
        $first = $starts === [] ? 0 : min($starts);
        if ($this->queries) {
            $result += ['queries' => $breakdown->queries, 'query_us' => $breakdown->queryUs];
            foreach (self::slowest($breakdown->byQuery) as $key => [$times, $us, $origin, $start]) {
                [$connection, $sql] = explode("\0", $key, 2);
                if (strlen($sql) > self::MAX_SQL_BYTES) {
                    $sql = mb_strcut($sql, 0, self::MAX_SQL_BYTES - 3, 'UTF-8') . '…';
                }
                $parts[] = ['kind' => 'query', 'connection' => $connection, 'sql' => $sql, 'times' => $times, 'us' => $us, 'start_us' => intdiv($start - $first, 1000)]
                    + ($origin === null ? [] : ['origin' => $origin]);
            }
        }
        if ($this->calls) {
            $us = array_sum(array_map(static fn (array $span) => intdiv($span[1] - $span[0], 1000), self::merged($breakdown->spans)));
            $result += ['calls' => $breakdown->calls, 'call_us' => $us];
            foreach (self::slowest($breakdown->byCall) as $key => [$times, $us, $origin, $start, $failed]) {
                [$method, $host, $path] = explode(' ', $key, 3);
                $parts[] = ['kind' => 'call', 'method' => $method, 'host' => $host, 'path' => $path, 'times' => $times, 'us' => $us, 'start_us' => intdiv($start - $first, 1000), 'failed' => $failed]
                    + ($origin === null ? [] : ['origin' => $origin]);
            }
        }

        return $result + ['parts' => $parts];
    }

    /** The entries that took the most time together. */
    private static function slowest(array $entries): array
    {
        uasort($entries, static fn (array $a, array $b) => $b[1] <=> $a[1]);

        return array_slice($entries, 0, self::MAX_PARTS, true);
    }
}
