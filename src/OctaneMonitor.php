<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\OctaneStore;
use Faultbox\Laravel\Support\Uuid;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Keeps one Octane worker's record up to date: what it's doing now, how many
 * requests it served, its memory, and slow requests that ended. A busy worker
 * can't report on itself, so nothing is sent from here: faultbox:flush reads
 * every worker's record once a minute, from another process (OctaneWatchdog).
 *
 * Under FrankenPHP the workers are threads of one process and share its PID,
 * so each one gets a random ID.
 *
 * Only the method, route pattern and user ID of a request are recorded: never
 * its URL, query string, parameter values or body.
 */
final class OctaneMonitor
{
    /** Seconds between memory samples. */
    private const SAMPLE_EVERY = 30.0;

    /** Samples and ended requests kept for the next flushes, newest last. */
    private const KEEP = 20;

    /** Seconds without writing after the store failed, so an outage costs one timeout. */
    private const PAUSE = 60.0;

    public const NO_ROUTE = '(no route)';

    /** How a stream ended, as given by Faultbox::stream(). */
    public const COMPLETED = 'completed';

    public const CLIENT_GONE = 'client_gone';

    public const LIFETIME = 'lifetime';

    private ?array $record = null;

    private float $sampledAt = 0.0;

    private float $pausedUntil = 0.0;

    private ?string $streamEnd = null;

    /**
     * @param array<string, int|float> $thresholds seconds per route name or URI pattern; 0 never counts as stuck
     * @param \Closure(): float $clock
     */
    public function __construct(
        private readonly OctaneStore $store,
        private readonly float $stuckAfter,
        private readonly array $thresholds,
        private readonly bool $sendUserId,
        private readonly \Closure $clock,
    ) {
    }

    public function workerStarting(): void
    {
        $now = ($this->clock)();
        $id = Uuid::v7();
        $this->record = [
            'id' => $id,
            'host' => self::host(),
            'process' => self::process(getmypid() ?: 0),
            'started' => $now,
            'seen' => $now,
            'state' => 'running',
            'requests' => 0,
            'streams' => 0,
            'memory' => memory_get_usage(),
            'current' => null,
            'samples' => [],
            'ended' => [],
        ];
        $this->save();
        // Without a running scheduler nobody else cleans up.
        foreach ($this->store->all() as $other => $record) {
            if (($record['state'] ?? '') !== 'running' && $now - (float) ($record['seen'] ?? 0) > 3600) {
                $this->store->forget($other);
            }
        }
    }

    public function requestReceived(?Request $request): void
    {
        if ($this->record === null) {
            return;
        }
        if ($this->record['current'] !== null) {
            $this->finish('error'); // its end was never announced
        }
        $now = ($this->clock)();
        $this->streamEnd = null;
        $this->record['seen'] = $now;
        $this->record['current'] = [
            'id' => Uuid::v7(),
            'method' => $request?->getMethod() ?? 'GET',
            'route' => self::NO_ROUTE, // not matched yet
            'user' => null,
            'started' => $now,
            'threshold' => $this->stuckAfter,
            'stream' => false,
        ];
        $this->save();
    }

    public function routeMatched(string $uri, ?string $name): void
    {
        if (! isset($this->record['current'])) {
            return;
        }
        $this->record['current']['route'] = self::pattern($uri);
        $this->record['current']['threshold'] = $this->threshold($uri, $name);
        $this->save();
    }

    public function authenticated(mixed $id): void
    {
        if (! $this->sendUserId || ! isset($this->record['current']) || ! is_scalar($id)) {
            return;
        }
        $id = mb_strcut((string) $id, 0, 64);
        if ($this->record['current']['user'] !== $id) {
            $this->record['current']['user'] = $id;
            $this->save();
        }
    }

    /** The app returned its response. A streamed one only starts running now. */
    public function requestHandled(mixed $response): void
    {
        if (isset($this->record['current']) && $response instanceof StreamedResponse) {
            $this->record['current']['stream'] = true;
            $this->record['streams']++;
            $this->save();
        }
    }

    /** Faultbox::stream() says why it stopped. */
    public function streamEnded(string $reason): void
    {
        $this->streamEnd = $reason;
    }

    public function requestEnded(bool $error = false): void
    {
        if (! isset($this->record['current'])) {
            return;
        }
        $this->finish(match (true) {
            $error => 'error',
            ! $this->record['current']['stream'] => self::COMPLETED,
            $this->streamEnd !== null => $this->streamEnd,
            connection_aborted() !== 0 => self::CLIENT_GONE,
            default => self::COMPLETED,
        });
        $this->save();
    }

    public function workerStopping(): void
    {
        $this->stop('stopped', null);
    }

    /**
     * PHP is shutting down. After exit() or a fatal error Octane doesn't
     * announce that the worker stopped, but shutdown functions still run.
     */
    public function shutdown(?array $lastError): void
    {
        $message = (string) ($lastError['message'] ?? '');
        $fatal = in_array($lastError['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
        $this->stop('crashed', match (true) {
            $fatal && str_starts_with($message, 'Allowed memory size') => 'memory_limit',
            $fatal && str_starts_with($message, 'Maximum execution time') => 'timeout',
            $fatal => 'fatal_error',
            default => 'exit',
        });
    }

    private function stop(string $state, ?string $reason): void
    {
        if ($this->record === null) {
            return;
        }
        if ($this->record['current'] !== null) {
            $this->finish('crashed', always: $state === 'crashed');
        }
        $this->record['seen'] = ($this->clock)();
        $this->record['state'] = $state;
        $this->record['reason'] = $reason;
        $this->pausedUntil = 0.0;
        $this->save();
        $this->record = null; // the shutdown function also runs after a clean stop
    }

    private function finish(string $end, bool $always = false): void
    {
        $now = ($this->clock)();
        $request = $this->record['current'];
        $this->record['current'] = null;
        $this->record['seen'] = $now;
        $this->record['requests']++;
        $this->record['memory'] = memory_get_usage();
        if ($always || self::stuck($request, $now)) {
            $this->push('ended', ['at' => $now, 'end' => $end] + $request);
        }
        if ($now - $this->sampledAt >= self::SAMPLE_EVERY) {
            $this->sampledAt = $now;
            $this->push('samples', ['at' => $now, 'memory' => $this->record['memory'], 'requests' => $this->record['requests']]);
        }
    }

    private function push(string $list, array $item): void
    {
        $this->record[$list][] = $item;
        $this->record[$list] = array_slice($this->record[$list], -self::KEEP);
    }

    private function save(): void
    {
        $now = ($this->clock)();
        if ($now < $this->pausedUntil) {
            return;
        }
        try {
            $this->store->put($this->record['id'], $this->record);
        } catch (\Throwable) {
            $this->pausedUntil = $now + self::PAUSE;
        }
    }

    /** A route's URI as the server accepts it: other characters become *. */
    private static function pattern(string $uri): string
    {
        $uri = '/' . ltrim((string) preg_replace('/[^A-Za-z0-9._~:*{}?\/-]+/', '*', $uri), '/');
        if (strlen($uri) > 200) {
            $cut = substr($uri, 0, 200);
            $uri = substr($cut, 0, (int) strrpos($cut, '/')) . '/*';
        }

        return $uri;
    }

    private function threshold(string $uri, ?string $name): float
    {
        foreach ($this->thresholds as $pattern => $seconds) {
            $pattern = (string) $pattern;
            if (fnmatch(ltrim($pattern, '/'), ltrim($uri, '/'), FNM_NOESCAPE) || ($name !== null && fnmatch($pattern, $name, FNM_NOESCAPE))) {
                return max(0.0, (float) $seconds);
            }
        }

        return $this->stuckAfter;
    }

    /** Whether a request has run past its threshold. */
    public static function stuck(array $request, float $now): bool
    {
        $threshold = (float) ($request['threshold'] ?? 0);

        return $threshold > 0 && $now - (float) ($request['started'] ?? $now) >= $threshold;
    }

    public static function host(): string
    {
        $host = strtolower((string) preg_replace('/[^A-Za-z0-9._-]/', '-', gethostname() ?: 'unknown'));

        return substr($host, 0, 100) ?: 'unknown';
    }

    /**
     * Identifies a running process by its PID and start time, because a
     * restarted container often gets the same PID again. Null when it isn't
     * running or, without /proc (macOS, Windows), can't be looked up.
     */
    public static function process(int $pid): ?string
    {
        $stat = @file_get_contents("/proc/$pid/stat");
        if ($stat === false || ($end = strrpos($stat, ')')) === false) {
            return null;
        }
        // The command name in parentheses may hold spaces; starttime is field 22.
        $fields = explode(' ', substr($stat, $end + 2));

        return isset($fields[19]) ? $pid . ':' . $fields[19] : null;
    }
}
