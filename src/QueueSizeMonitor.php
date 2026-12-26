<?php

namespace Faultbox\Laravel;

use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\RedisQueue;

/**
 * How many jobs wait in each queue, and for how long the oldest has: what
 * job runs can't show when workers are behind or have stopped. The scheduled
 * faultbox:flush asks once a minute. Only counts and a time are sent, never
 * anything from a payload.
 *
 * It asks about the default connection's queue, the ones listed in
 * `faultbox.queue.sizes.queues`, and those a worker listened to in the last
 * week. Workers note theirs in a cache store, which the scheduler must share.
 */
final class QueueSizeMonitor
{
    /** Queues asked about at most; listed ones go first. */
    private const MAX_QUEUES = 50;

    /** The most seconds one report may take: the scheduler waits for it. */
    private const BUDGET = 10.0;

    /** A failure that took this many seconds is a server that can't be reached. */
    private const SLOW_FAILURE = 0.5;

    /** How often, in seconds, a worker checks that its queues are noted. */
    private const NOTE_EVERY = 300;

    /** Seconds before a noted queue is written again, and until it's forgotten. */
    private const RENEW_AFTER = 3600;

    private const FORGET_AFTER = 7 * 86_400;

    /** Jobs at the front of a Redis list that are looked at. */
    private const PEEK = 10;

    /** The server takes no longer wait than this, in milliseconds. */
    private const MAX_WAIT = 366 * 86_400_000;

    /** Drivers whose jobs never wait. */
    private const NO_QUEUE = ['sync', 'null', 'deferred', 'background'];

    /** @var array<string, float> when this process last looked after a worker's queues */
    private array $noted = [];

    /**
     * @param list<string> $listed "queue" or "connection:queue"
     * @param \Closure(): Store $store resolved late: most processes never need it
     * @param \Closure(): float $clock
     */
    public function __construct(
        private readonly Application $app,
        private readonly array $listed,
        private readonly \Closure $store,
        private readonly string $prefix,
        private readonly \Closure $clock,
    ) {
    }

    /** A worker is about to look for jobs. Runs before every one, so it does next to nothing. */
    public function looping(string $connection, string $queues): void
    {
        $now = ($this->clock)();
        $worker = $connection . "\0" . $queues;
        if ($now - ($this->noted[$worker] ?? 0.0) < self::NOTE_EVERY) {
            return;
        }
        $this->noted[$worker] = $now; // first: a store that's down isn't asked again on the next loop
        $seen = $this->read('seen');
        $changed = false;
        foreach (explode(',', $queues) as $queue) {
            $id = $connection . ':' . trim($queue);
            if ($now - (float) ($seen[$id] ?? 0) >= self::RENEW_AFTER) {
                $seen[$id] = $now;
                $changed = true;
            }
        }
        if ($changed) {
            arsort($seen);
            $seen = array_filter($seen, static fn ($at) => $now - (float) $at < self::FORGET_AFTER);
            ($this->store)()->put($this->prefix . 'seen', array_slice($seen, 0, self::MAX_QUEUES, true), self::FORGET_AFTER);
        }
    }

    /** Whether the app has a queue that jobs can wait in, as far as its config tells. */
    public function hasQueues(): bool
    {
        return $this->listed !== [] || $this->connections($this->defaultConnection()) !== [];
    }

    /** @return list<array> one item per queue that could be reached */
    public function report(): array
    {
        $started = microtime(true);
        $now = ($this->clock)();
        $timestamp = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $now), new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $before = $this->read('state');
        $items = $state = $unreachable = [];
        foreach ($this->queues() as $id => [$connection, $queue]) {
            if (isset($unreachable[$connection])) {
                continue;
            }
            $asked = microtime(true);
            if ($asked - $started >= self::BUDGET) {
                break;
            }
            try {
                [$sizes, $since, $kept] = $this->measure($connection, $queue, $now, $before[$id] ?? []);
            } catch (\Throwable) {
                // A queue that can't be asked is left out, so Faultbox shows
                // that nothing is known about it rather than an empty queue.
                if (microtime(true) - $asked >= self::SLOW_FAILURE) {
                    $unreachable[$connection] = true;
                }
                continue;
            }
            // Nothing can have waited since before the queue was last empty.
            // That catches jobs whose payload is older than their stay here,
            // such as those of queue:retry.
            if ($sizes['pending'] === 0) {
                [$since, $kept['empty']] = [null, $now];
            } elseif (isset($before[$id]['empty'])) {
                $kept['empty'] = $before[$id]['empty'];
                $since = $since === null ? null : max($since, (float) $kept['empty']);
            }
            $state[$id] = $kept;
            $item = ['connection' => $connection, 'queue' => $queue, 'timestamp' => $timestamp] + $sizes;
            if ($since !== null) {
                $item['oldest_wait_ms'] = min(self::MAX_WAIT, max(0, (int) round(($now - $since) * 1000)));
            }
            $items[] = $item;
        }
        if ($state !== []) {
            try {
                ($this->store)()->put($this->prefix . 'state', $state, 86_400);
            } catch (\Throwable) {
                // Only makes the oldest wait less exact.
            }
        }

        return $items;
    }

    /**
     * What one queue holds, since when its oldest job waits (null when not
     * known) and what to remember for the next report.
     *
     * @return array{0: array<string, int>, 1: ?float, 2: array<string, mixed>}
     */
    private function measure(string $connection, string $name, float $now, array $before): array
    {
        $queue = $this->app->make('queue')->connection($connection);
        if ($queue instanceof RedisQueue) {
            return $this->measureRedis($queue, $name, $now, $before);
        }
        // Laravel before 12.19 only has size(), which can include delayed and running jobs.
        if (! method_exists($queue, 'pendingSize')) {
            return [['pending' => max(0, (int) $queue->size($name))], null, []];
        }
        $pending = max(0, (int) $queue->pendingSize($name));
        $since = $pending > 0 ? $queue->creationTimeOfOldestPendingJob($name) : null;

        return [
            ['pending' => $pending, 'delayed' => max(0, (int) $queue->delayedSize($name)), 'reserved' => max(0, (int) $queue->reservedSize($name))],
            is_numeric($since) ? (float) $since : null,
            [],
        ];
    }

    /**
     * Laravel's own numbers mislead here in two ways. Only a worker moves
     * delayed jobs and retries to the list once they're due, so with no
     * worker left they'd never count as waiting. And its oldest job is
     * dated by when it was first dispatched, delays and earlier attempts
     * included.
     */
    private function measureRedis(RedisQueue $queue, string $name, float $now, array $before): array
    {
        $redis = $queue->getConnection();
        $key = method_exists($queue, 'getQueueRedisKey') // in a cluster it differs from getQueue()
            ? (fn (): string => $this->getQueueRedisKey($name))->call($queue)
            : $queue->getQueue($name);
        $until = (int) $now;

        $listed = (int) $redis->llen($key);
        $due = (int) $redis->zcount($key . ':delayed', '-inf', (string) $until);
        $sizes = [
            'pending' => $listed + $due,
            'delayed' => max(0, (int) $redis->zcard($key . ':delayed') - $due),
            'reserved' => (int) $redis->zcard($key . ':reserved'),
        ];
        $since = $kept = [];
        if ($due > 0) {
            // Scored by when they became due.
            $first = $redis->zrangebyscore($key . ':delayed', '-inf', (string) $until, ['withscores' => true, 'limit' => ['offset' => 0, 'count' => 1]]);
            if (is_array($first) && is_numeric($score = reset($first))) {
                $since[] = (float) $score;
            }
        }
        foreach ($listed > 0 ? array_values((array) $redis->lrange($key, 0, self::PEEK - 1)) : [] as $i => $raw) {
            $payload = is_string($raw) ? json_decode($raw, true) : null;
            $payload = is_array($payload) ? $payload : [];
            $created = $payload['createdAt'] ?? null; // since Laravel 12.19
            $attempts = (int) ($payload['attempts'] ?? 0);
            if ($attempts === 0 && is_numeric($created)) {
                $since[] = (float) $created + max(0, (int) ($payload['delay'] ?? 0));
            } elseif ($i === 0) {
                // When a retry came back isn't in its payload: it counts from
                // the first report that found it at the front.
                $job = md5(($payload['uuid'] ?? $payload['id'] ?? (string) $raw) . ':' . $attempts);
                $kept = ['job' => $job, 'since' => ($before['job'] ?? null) === $job ? (float) $before['since'] : $now];
                $since[] = $kept['since'];
            }
        }

        return [$sizes, $since === [] ? null : min($since), $kept];
    }

    /** @return array<string, array{0: string, 1: string}> connection and queue, by "connection:queue" */
    private function queues(): array
    {
        $default = $this->defaultConnection();
        $wanted = [];
        foreach ($this->listed as $entry) {
            [$connection, $queue] = array_pad(explode(':', $entry, 2), 2, '');
            $wanted[] = $queue !== '' && $this->config($connection) !== null ? [$connection, $queue] : [$default, $entry];
        }
        $wanted[] = [$default, null]; // its own default queue
        $now = ($this->clock)();
        foreach ($this->read('seen') as $id => $at) {
            if ($now - (float) $at < self::FORGET_AFTER) {
                $wanted[] = explode(':', (string) $id, 2);
            }
        }
        $queues = [];
        foreach ($wanted as [$from, $queue]) {
            foreach ($this->connections($from) as $connection) {
                $name = $queue ?? $this->config($connection)['queue'] ?? 'default';
                if (is_string($name) && preg_match('/^[\x21-\x7E]{1,255}$/', $name)) {
                    $queues[$connection . ':' . $name] ??= [$connection, $name];
                }
            }
        }

        return array_slice($queues, 0, self::MAX_QUEUES, true);
    }

    /** @return list<string> the connections behind this one: itself, those it fails over to, or none */
    private function connections(string $name, int $depth = 0): array
    {
        $driver = $this->config($name)['driver'] ?? 'null';
        if ($driver === 'failover' && $depth < 3) {
            $behind = array_filter((array) ($this->config($name)['connections'] ?? []), 'is_string');

            return array_merge([], ...array_map(fn (string $c) => $this->connections($c, $depth + 1), array_values($behind)));
        }

        return in_array($driver, [...self::NO_QUEUE, 'failover'], true) ? [] : [$name];
    }

    private function config(string $connection): ?array
    {
        $all = $this->app->make('config')->get('queue.connections');
        $config = is_array($all) ? $all[$connection] ?? null : null;

        return is_array($config) ? $config : null;
    }

    private function defaultConnection(): string
    {
        return (string) $this->app->make('config')->get('queue.default');
    }

    /** Without the store, the listed queues are still reported. */
    private function read(string $key): array
    {
        try {
            $value = ($this->store)()->get($this->prefix . $key);
        } catch (\Throwable) {
            return [];
        }

        return is_array($value) ? $value : [];
    }
}
