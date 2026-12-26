<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\Origin;

/**
 * Counts the calls the app makes to other services through Laravel's HTTP
 * client: per host and 5-minute period, how many, how they ended and how
 * long they took, plus a few samples of the slow and failed ones. Totals are
 * pooled across processes and sent about once a minute (Support\OutgoingPool).
 *
 * Every attempt counts, so a call retried three times is three calls. A
 * redirect counts once, under the host that answered. Not seen: calls that
 * don't go through Laravel's client (Guzzle directly, SDKs with their own
 * cURL client), and, with Guzzle 8, a host that stops halfway through its
 * answer, because Laravel fires no event for that.
 *
 * URLs often carry secrets. Only the host and a path pattern leave the app:
 * never query strings, user info, headers, bodies or error messages (cURL's
 * contain the whole URL).
 */
final class OutgoingMonitor
{
    /** How a call can end. */
    public const OUTCOMES = ['ok', 'client_error', 'rate_limited', 'server_error', 'timed_out', 'connection_failed'];

    /** The outcomes that count as the host failing. */
    public const FAILURES = ['server_error', 'timed_out', 'connection_failed'];

    public const OTHER = '(other)';

    /** Upper bounds (ms) of the duration buckets; one more holds the rest. The server's JobBucketBounds. */
    private const BUCKETS = [10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10_000, 30_000, 60_000, 300_000];

    /** @internal shared with RequestMonitor */
    public const BUCKET_COUNT = 14;

    /** Seconds per period. */
    private const PERIOD = 300;

    /** The server rejects anything older than 24 hours; stop a little short of it. */
    private const MAX_AGE = 86_400 - 600;

    /** Host and period pairs per flush; the rest are counted under OTHER. */
    private const MAX_TOTALS = 200;

    private const MAX_SAMPLES = 50;

    private const SAMPLES_PER_HOST = 5;

    /** @var \WeakMap<object, array{0: int, 1: ?string}> running calls' start (hrtime) and line in the app, keyed by their PSR-7 request */
    private \WeakMap $running;

    /** @var array<string, array> */
    private array $totals = [];

    /** @var list<array> */
    private array $samples = [];

    /**
     * @param list<string> $ignore hosts not to count; * is a wildcard
     * @param list<string> $group host patterns counted as one host, e.g. *.myshopify.com
     * @param \Closure(): float $clock the time, for periods and timestamps
     * @param \Closure(): ?string $correlationId the current request's, or the current job run's ID
     * @param string $basePath the app's directory
     */
    public function __construct(
        private readonly int $slowMs,
        private readonly array $ignore,
        private readonly array $group,
        private readonly \Closure $clock,
        private readonly \Closure $correlationId,
        private readonly string $basePath,
        private readonly ?BreakdownMonitor $breakdown = null,
    ) {
        $this->running = new \WeakMap();
    }

    /**
     * A call starts. Laravel's events wrap a call in different Request
     * objects, but the PSR-7 request inside is the same one from start to
     * end, so it identifies the call even in a pool. A start that never gets
     * an end (a redirect hop) disappears with its request.
     *
     * @param object $request Illuminate\Http\Client\Request
     */
    public function sending(object $request): void
    {
        $psr = $request->toPsrRequest();
        $uri = $psr->getUri();
        $host = $this->host($uri->getHost(), $uri->getPort());
        if ($host === null) {
            return;
        }
        // Here and not at the end: a pool's answers come in somewhere else.
        $this->running[$psr] = [$start = (int) hrtime(true), $origin = Origin::find($this->basePath)];
        $this->breakdown?->callStarted($psr, $start, self::method($psr->getMethod()), $host, self::pathPattern($uri->getPath()), $origin);
    }

    /** @param object $response Illuminate\Http\Client\Response */
    public function received(object $request, object $response): void
    {
        $status = (int) $response->status();
        $outcome = match (true) {
            $status >= 500 => 'server_error',
            $status === 429 => 'rate_limited',
            $status >= 400 => 'client_error',
            default => 'ok',
        };
        // Guzzle's own measurement, when there is one: in a pool, the event
        // can come a while after the answer.
        $seconds = $response->transferStats?->getTransferTime();
        $this->finish($request->toPsrRequest(), $outcome, $status, $seconds === null ? null : (int) round($seconds * 1000));
    }

    public function failed(object $request, \Throwable $e): void
    {
        $this->finish($request->toPsrRequest(), self::timedOut($e) ? 'timed_out' : 'connection_failed', null, null);
    }

    /**
     * Laravel reports timeouts and refused connections alike, as a
     * ConnectionException. Guzzle 8 has an exception class per kind; with
     * Guzzle 7, cURL's error number tells (28 is a timeout).
     */
    private static function timedOut(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (is_a($cause, 'GuzzleHttp\Exception\NetworkTimeoutException') || is_a($cause, 'GuzzleHttp\Exception\ConnectTimeoutException')) {
                return true;
            }
            if (method_exists($cause, 'getHandlerContext') && ($cause->getHandlerContext()['errno'] ?? null) === 28) {
                return true;
            }
        }

        return preg_match('/cURL error 28\b/', $e->getMessage()) === 1;
    }

    private function finish(object $psr, string $outcome, ?int $status, ?int $ms): void
    {
        [$started, $origin] = $this->running[$psr] ?? [null, null];
        unset($this->running[$psr]);
        $uri = $psr->getUri();
        $host = $this->host($uri->getHost(), $uri->getPort());
        if ($host === null) {
            return;
        }
        $ms = max(0, $ms ?? ($started === null ? 0 : intdiv((int) (hrtime(true) - $started), 1_000_000)));
        $method = self::method($psr->getMethod());
        $path = self::pathPattern($uri->getPath());
        $failed = in_array($outcome, self::FAILURES, true);
        $this->breakdown?->call($psr, $started ?? (int) hrtime(true) - $ms * 1_000_000, $ms, $method, $host, $path, $origin, $failed);
        $now = ($this->clock)();

        $buckets = array_fill(0, self::BUCKET_COUNT, 0);
        $buckets[self::bucket($ms)] = 1;
        $total = ['host' => $host, 'period' => intdiv((int) $now, self::PERIOD) * self::PERIOD]
            + array_fill_keys(self::OUTCOMES, 0) + ['total_ms' => $ms, 'max_ms' => $ms, 'buckets' => $buckets];
        $total[$outcome] = 1;
        if (count($this->totals) >= self::MAX_TOTALS) {
            $this->totals = self::recent($this->totals, 'period', $now); // a command that runs for days
        }
        self::addTotal($this->totals, $total, self::MAX_TOTALS);

        if ($failed || $ms >= $this->slowMs) {
            $sample = [
                'at' => $now,
                'method' => $method,
                'host' => $host,
                'path' => $path,
                'outcome' => $outcome,
                'duration_ms' => $ms,
            ];
            if ($status !== null) {
                $sample['status'] = $status;
            }
            if ($origin !== null) {
                $sample['origin'] = $origin;
            }
            if (is_string($id = ($this->correlationId)()) && $id !== '') {
                $sample['correlation_id'] = substr($id, 0, 200);
            }
            self::addSample($this->samples, $sample, self::MAX_SAMPLES);
        }
    }

    /**
     * What was counted since the last drain.
     *
     * @return array{totals: array<string, array>, samples: list<array>}
     */
    public function drain(): array
    {
        $out = ['totals' => $this->totals, 'samples' => $this->samples];
        $this->totals = $this->samples = [];

        return $out;
    }

    /**
     * Adds $total to $totals, keyed by host and period. With $max pairs
     * already there, a new one goes under OTHER.
     *
     * @internal shared with Support\OutgoingPool
     */
    public static function addTotal(array &$totals, array $total, int $max): void
    {
        $id = $total['host'] . ' ' . $total['period'];
        if (! isset($totals[$id]) && count($totals) >= $max) {
            $total['host'] = self::OTHER;
            $id = self::OTHER . ' ' . $total['period'];
        }
        if (! isset($totals[$id])) {
            $totals[$id] = $total;

            return;
        }
        $into = &$totals[$id];
        foreach (self::OUTCOMES as $outcome) {
            $into[$outcome] += $total[$outcome];
        }
        $into['total_ms'] += $total['total_ms'];
        $into['max_ms'] = max($into['max_ms'], $total['max_ms']);
        foreach ($total['buckets'] as $i => $n) {
            $into['buckets'][$i] += $n;
        }
    }

    /**
     * Keeps $sample unless there are enough already, in all or of its host.
     *
     * @internal shared with Support\OutgoingPool
     */
    public static function addSample(array &$samples, array $sample, int $max): void
    {
        if (count($samples) >= $max || count(array_keys(array_column($samples, 'host'), $sample['host'], true)) >= self::SAMPLES_PER_HOST) {
            return;
        }
        $samples[] = $sample;
    }

    /**
     * Pooled totals and samples as the API takes them. Those too old for the
     * server are left out: one would make it reject the whole batch.
     *
     * @param  array{totals: array<string, array>, samples: list<array>}  $pooled
     * @return array{0: list<array>, 1: list<array>} totals and samples
     */
    public static function items(array $pooled, float $now): array
    {
        $totals = $samples = [];
        foreach (self::recent($pooled['totals'], 'period', $now) as $total) {
            $at = self::timestamp((float) $total['period']);
            unset($total['period']);
            $totals[] = ['timestamp' => $at] + $total;
        }
        foreach (self::recent($pooled['samples'], 'at', $now) as $sample) {
            $at = self::timestamp((float) $sample['at']);
            unset($sample['at']);
            $samples[] = ['timestamp' => $at] + $sample;
        }

        return [$totals, $samples];
    }

    private static function recent(array $items, string $key, float $now): array
    {
        return array_filter($items, static fn (array $item): bool => $now - $item[$key] < self::MAX_AGE);
    }

    /** The host to count under, or null when it's ignored. */
    private function host(string $host, ?int $port): ?string
    {
        $host = strtolower(rtrim($host, '.'));
        $named = $port === null ? $host : $host . ':' . $port; // PSR-7 gives null for the scheme's usual port
        foreach ($this->ignore as $pattern) {
            if (fnmatch(strtolower($pattern), $host) || fnmatch(strtolower($pattern), $named)) {
                return null;
            }
        }
        foreach ($this->group as $pattern) {
            $pattern = strtolower($pattern);
            if (fnmatch($pattern, $host) || fnmatch($pattern, $named)) {
                $named = $pattern;
                break;
            }
        }

        // The server's rule for hosts; one it would reject is still counted.
        return strlen($named) <= 255 && preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9._*-]+)(:\d{1,5})?$/', $named) === 1 ? $named : self::OTHER;
    }

    private static function method(string $method): string
    {
        $method = strtoupper($method);

        return preg_match('/^[A-Z]{1,16}$/', $method) === 1 ? $method : 'OTHER';
    }

    /**
     * The path with everything that could identify someone or grant access
     * replaced by *: segments with a digit (IDs, dates, most tokens) except
     * versions such as v1, segments with unusual characters (emails), and
     * long unbroken runs of letters, which is what an all-letter token looks
     * like. Plain words stay, so /v1/customers/cus_9s6 is /v1/customers/*.
     * A short name made only of letters can't be told from a word: it stays.
     */
    public static function pathPattern(string $path): string
    {
        $segments = explode('/', ltrim($path, '/'));
        foreach ($segments as &$segment) {
            if (! self::plain(rawurldecode($segment))) {
                $segment = '*';
            }
        }
        unset($segment);
        $pattern = '/' . implode('/', $segments);
        if (strlen($pattern) > 200) {
            $pattern = substr($pattern, 0, (int) strrpos(substr($pattern, 0, 198), '/')) . '/*';
        }

        return $pattern;
    }

    private static function plain(string $segment): bool
    {
        if ($segment === '' || preg_match('/^v\d{1,3}(\.\d{1,3})?$/i', $segment) === 1) {
            return true;
        }

        return preg_match('/^[A-Za-z._~:-]+$/D', $segment) === 1
            && preg_match('/[A-Za-z]{20}/', $segment) !== 1                    // secretsecretsecretsecret
            && preg_match('/(?=[a-z]*[A-Z])[A-Za-z]{16}/', $segment) !== 1; // XyZabCdEfGhIjKlM
    }

    public static function bucket(int $ms): int
    {
        foreach (self::BUCKETS as $i => $bound) {
            if ($ms <= $bound) {
                return $i;
            }
        }

        return count(self::BUCKETS);
    }

    private static function timestamp(float $at): string
    {
        return \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $at), new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
