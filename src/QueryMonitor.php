<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\QueryExecution;
use Faultbox\Laravel\Support\SqlShape;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;

/**
 * Counts the database queries of each request, job and command, per shape:
 * the statement with its values taken out (Support\SqlShape). Slow ones, and
 * ones repeated many times in the same request (a possible N+1), are also
 * kept as examples, with the line in the app they came from.
 *
 * This runs on every query, so it only counts in memory. Afterwards the
 * totals are appended to a file shared by the machine's processes
 * (Support\QueryPool); whichever process finds a minute has passed adds them
 * up and sends them.
 *
 * Bindings are never read.
 */
final class QueryMonitor
{
    /** Laravel's own monitoring tools, by their quoted tables. */
    public const DEFAULT_IGNORE = ['*[`"]telescope_*', '*[`"]pulse_*'];

    /**
     * Upper bounds of the duration buckets, in microseconds; one more holds
     * everything slower. The server's store.QueryBucketBounds.
     */
    public const BUCKETS = [500, 1_000, 2_500, 5_000, 10_000, 25_000, 50_000, 100_000, 250_000, 500_000, 1_000_000, 2_500_000, 10_000_000];

    /** The server rejects anything older than 24 hours; stop a little short of it. */
    private const MAX_AGE = 86_400 - 600;

    /** The server's limit for one duration: 7 days. */
    private const MAX_US = 604_800_000_000;

    /** Shapes counted by name in one request, job or command. */
    private const MAX_SHAPES = 500;

    /** Minutes a long command is counted by; after these, by the hour. */
    private const MAX_MINUTES = 240;

    /** Examples of each kind from one request, job or command. */
    private const MAX_EXAMPLES = 10;

    /** Per send. */
    private const MAX_SOURCES = 2_000;

    private const MAX_SAMPLES = 50;

    private const SAMPLES_PER_SHAPE = 5;

    /** Statements whose shape is remembered, and how long they may be. */
    private const MEMO_COUNT = 500;

    private const MEMO_BYTES = 2_048;

    /** How long, and how many, a long-lived worker keeps notes before it writes them to the file. */
    private const HOLD_SECONDS = 10.0;

    private const HOLD_COUNT = 500;

    /** @var list<QueryExecution> what is running: a job inside a worker's command, for example */
    private array $running = [];

    /** @var array<string, string|false> shape by driver and statement; false when ignored */
    private array $memo = [];

    /** @var list<array{0: string, 1: string}> connection and shape, numbered for the notes */
    private array $shapes = [];

    /** @var array<string, int> their numbers */
    private array $numbers = [];

    /** @var list<array> see drain() */
    private array $notes = [];

    private float $notedAt = 0.0;

    private bool $longLived = false;

    /**
     * @param int $repeatedAfter how often one request may run a query before it counts as repeated
     * @param list<string> $ignore shapes not to count; * is a wildcard
     * @param list<string> $ignoreRoutes as RequestMonitor's
     * @param list<string> $ignoreCommands as CommandMonitor's
     * @param bool $console whether this process runs commands and jobs, not requests
     * @param string $basePath the app's directory
     * @param \Closure(): float $clock
     * @param \Closure(): ?string $correlationId the current request's
     */
    public function __construct(
        private readonly int $slowMs,
        private readonly int $repeatedAfter,
        private readonly array $ignore,
        private readonly array $ignoreRoutes,
        private readonly array $ignoreCommands,
        private readonly bool $console,
        private readonly string $basePath,
        private readonly \Closure $clock,
        private readonly \Closure $correlationId,
    ) {
    }

    // ---- what is running ----

    /** Octane received a request: nothing of the last one may count for it. */
    public function requestStarted(): void
    {
        $this->longLived = true;
        $this->running = [];
    }

    /** The app has a response, so the request's route is known. */
    public function requestHandled(Request $request): void
    {
        $execution = end($this->running) ?: null;
        if ($execution === null) {
            $this->running[] = $execution = new QueryExecution();
        } elseif ($execution->kind !== null && $execution->kind !== 'request') {
            return; // a request made by a command
        }
        $route = RequestMonitor::route($request, $this->ignoreRoutes);
        $execution->kind = 'request';
        $execution->ignored = $route === null;
        $execution->name = trim(implode(' ', $route ?? []));
        $execution->correlationId = (string) ($this->correlationId)();
    }

    /** The response has been sent, and what the app does after it is done. */
    public function requestEnded(): void
    {
        $execution = end($this->running) ?: null;
        if ($execution !== null && in_array($execution->kind, [null, 'request'], true)) {
            $this->finish(array_pop($this->running));
        }
    }

    public function jobStarting(object $job, string $name): void
    {
        $this->longLived = true;
        $execution = end($this->running) ?: null;
        // A job still here never ended. Queries before it in a worker are the
        // worker's own, looking for jobs.
        if ($execution !== null && ($execution->kind === 'job' || ($this->console && $execution->kind === null))) {
            $this->finish(array_pop($this->running));
        }
        $this->start($job, 'job', $name);
    }

    /** One command inside another, or inside a job or request, is part of it. */
    public function commandStarting(object $input, string $name): void
    {
        foreach ($this->running as $execution) {
            if ($execution->kind !== null) {
                return;
            }
        }
        if (! $this->console || $name === '' || CommandMonitor::matches($this->ignoreCommands, $name)) {
            return;
        }
        $this->running = []; // queries while the app started
        $this->start($input, 'command', preg_match('/^[A-Za-z0-9:_.-]{1,128}$/D', $name) === 1 ? $name : SqlShape::OTHER);
    }

    /** The job or command given at the start has ended. Returns false if it isn't running. */
    public function ended(object $of): bool
    {
        foreach ($this->running as $i => $execution) {
            if ($execution->of === $of) {
                array_map($this->finish(...), array_splice($this->running, $i));

                return true;
            }
        }

        return false;
    }

    /** The process is about to stop. */
    public function endAll(): void
    {
        array_map($this->finish(...), $this->running);
        $this->running = [];
    }

    private function start(object $of, string $kind, string $name): void
    {
        $this->running[] = $execution = new QueryExecution($of);
        $execution->kind = $kind;
        $execution->name = $name;
    }

    // ---- counting ----

    public function record(QueryExecuted $query): void
    {
        $connection = $query->connection;
        if ($connection->pretending()) {
            return; // not run
        }
        $driver = (string) $connection->getDriverName();
        $shape = $this->shape($query->sql, $driver);
        if ($shape === false) {
            return;
        }
        $name = (string) $query->connectionName;
        $key = (preg_match('/^[A-Za-z0-9_.:\\\\-]{1,64}$/D', $name) === 1 ? $name : SqlShape::OTHER) . "\0" . $shape;
        $us = max(0, min(self::MAX_US, (int) round((float) $query->time * 1000)));
        $now = ($this->clock)();

        if ($this->running === []) {
            $this->running[] = new QueryExecution();
        }
        $execution = $this->running[array_key_last($this->running)];
        $execution->queries++;
        $execution->us += $us;
        if (! isset($execution->shapes[$key]) && count($execution->shapes) >= self::MAX_SHAPES) {
            $key = substr($key, 0, strpos($key, "\0") + 1) . SqlShape::OTHER;
        }
        $total = $execution->shapes[$key] ?? [0, 0];
        $execution->shapes[$key] = [++$total[0], $total[1] + $us];

        $minute = intdiv((int) $now, 60) * 60;
        if (! isset($execution->minutes[$minute]) && count($execution->minutes) >= self::MAX_MINUTES) {
            $minute = intdiv((int) $now, 3600) * 3600;
        }
        $counts = &$execution->minutes[$minute][$key];
        $counts ??= [0, 0, 0];
        $counts[0]++;
        $counts[1] += $us;
        $counts[2] = max($counts[2], $us);
        $bucket = 3 + self::bucket($us);
        $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;

        if ($us >= $this->slowMs * 1000 && count($execution->slow) < self::MAX_EXAMPLES) {
            $execution->slow[] = [$now, $key, $us, $this->origin()];
        }
        if ($total[0] === $this->repeatedAfter && ! str_ends_with($key, "\0" . SqlShape::OTHER) && self::isRepeatable($query->sql)) {
            $execution->repeated[$key] = count($execution->repeated) < self::MAX_EXAMPLES ? $this->origin() : null;
        }
    }

    private function shape(string $sql, string $driver): string|false
    {
        $known = $driver . "\0" . $sql;
        if (isset($this->memo[$known])) {
            return $this->memo[$known];
        }
        $shape = SqlShape::of($sql, $driver);
        foreach ($this->ignore as $pattern) {
            if (fnmatch($pattern, $shape, FNM_NOESCAPE)) {
                $shape = false;
                break;
            }
        }
        if (strlen($sql) <= self::MEMO_BYTES) {
            if (count($this->memo) >= self::MEMO_COUNT) {
                $this->memo = [];
            }
            $this->memo[$known] = $shape;
        }

        return $shape;
    }

    /** Reads only, and not chunk() working through a table. */
    private static function isRepeatable(string $sql): bool
    {
        return preg_match('/^[\s(]*(select|with)\b/i', $sql) === 1
            && preg_match('/\b(limit \d{3,}|fetch next \d{3,} rows|top \(?\d{3,})/i', $sql) !== 1;
    }

    private static function bucket(int $us): int
    {
        foreach (self::BUCKETS as $i => $bound) {
            if ($us <= $bound) {
                return $i;
            }
        }

        return count(self::BUCKETS);
    }

    /** The line of the app that led here, such as app/Models/User.php:42. */
    private function origin(): ?string
    {
        $base = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/';
        $package = str_replace('\\', '/', __DIR__) . '/';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 100) as $frame) {
            $file = str_replace('\\', '/', $frame['file'] ?? '');
            $line = ':' . ($frame['line'] ?? 0);
            if (preg_match('~/[0-9a-f]{32,128}\.php$~D', $file) === 1) { // a compiled Blade view
                [$file, $line] = [self::bladeSource($frame['file']), '']; // the compiled line says nothing
            }
            if (! str_starts_with($file, $base) || str_contains($file, '/vendor/') || str_starts_with($file, $package)) {
                continue;
            }
            $file = substr($file, strlen($base));
            if ($file === 'artisan' || $file === 'public/index.php') {
                continue;
            }

            return preg_match('/^[^\s\p{C}:\/\\\\?#][^\p{C}:\\\\?#]*$/uD', $file) === 1 && strlen($file . $line) <= 255 ? $file . $line : null;
        }

        return null;
    }

    /** Blade ends a compiled view with a comment naming its source. */
    private static function bladeSource(string $file): string
    {
        $tail = @file_get_contents($file, false, null, max(0, (int) @filesize($file) - 1024));

        return is_string($tail) && preg_match('~/\*\*PATH (.+?) ENDPATH\*\*/~', $tail, $m) === 1 ? str_replace('\\', '/', $m[1]) : '';
    }

    // ---- notes ----

    private function finish(QueryExecution $execution): void
    {
        if ($execution->kind === null || $execution->ignored || $execution->queries === 0) {
            return;
        }
        if ($this->notes === []) {
            $this->notedAt = ($this->clock)();
        }
        $now = round(($this->clock)(), 3);
        foreach ($execution->minutes as $minute => $shapes) {
            $totals = [];
            foreach ($shapes as $key => $counts) {
                $total = [$this->number($key), $counts[1]];
                if ($counts[0] > 1) {
                    $total = [$total[0], $counts[1], $counts[0], $counts[2]];
                    foreach ($counts as $i => $n) {
                        if ($i > 2) {
                            array_push($total, $i - 3, $n);
                        }
                    }
                }
                $totals[] = $total;
            }
            $this->notes[] = ['q', $minute, $totals];
        }
        $source = $execution->name === SqlShape::OTHER ? ['', SqlShape::OTHER] : [$execution->kind, $execution->name];
        $this->notes[] = ['e', (int) $now, ...$source, $execution->queries, $execution->us];
        foreach ($execution->slow as [$at, $key, $us, $origin]) {
            $this->notes[] = ['x', round($at, 3), $this->number($key), 'slow', $us, 1, $origin ?? '', ...$source, $this->idOf($execution)];
        }
        $examples = 0;
        foreach ($execution->repeated as $key => $origin) {
            [$count, $us] = $execution->shapes[$key];
            $this->notes[] = ['r', (int) $now, $this->number($key), $count];
            if ($examples++ < self::MAX_EXAMPLES) {
                $this->notes[] = ['x', $now, $this->number($key), 'repeated', $us, $count, $origin ?? '', ...$source, $this->idOf($execution)];
            }
        }
    }

    private function idOf(QueryExecution $execution): string
    {
        return mb_strcut(mb_scrub($execution->correlationId, 'UTF-8'), 0, 200, 'UTF-8');
    }

    private function number(string $key): int
    {
        if (! isset($this->numbers[$key])) {
            $this->numbers[$key] = count($this->shapes);
            $this->shapes[] = explode("\0", $key, 2);
        }

        return $this->numbers[$key];
    }

    /**
     * What was noted since the last drain, and the shapes the notes refer to
     * by number. A long-lived worker holds on to it for a few seconds, so
     * that it doesn't open the file after every request or job.
     *
     *     ["q", minute, [[shape, µs] or [shape, µs, count, longest µs, bucket, count, ...], ...]]
     *     ["r", time, shape, times]                       repeated in one request
     *     ["e", time, kind, name, queries, µs]            one request, job or command
     *     ["x", time, shape, slow or repeated, µs, times, origin, kind, name, correlation ID]
     *
     * @return array{0: list<array{0: string, 1: string}>, 1: list<array>}
     */
    public function drain(bool $force = false): array
    {
        if ($this->longLived && ! $force && count($this->notes) < self::HOLD_COUNT && ($this->clock)() - $this->notedAt < self::HOLD_SECONDS) {
            return [[], []];
        }
        $out = [$this->shapes, $this->notes];
        $this->shapes = $this->numbers = $this->notes = [];

        return $out;
    }

    /**
     * Adds notes up to what the API takes: totals per shape and hour, per
     * connection and minute, and per request, job or command, and examples.
     * Notes too old for the server are left out: one would make it reject
     * the whole batch.
     *
     * @param  iterable<array>  $lines from QueryPool::add()
     * @return array{0: list<array>, 1: list<array>, 2: list<array>, 3: list<array>}
     */
    public static function items(iterable $lines, float $now): array
    {
        $shapes = $queries = $minutes = $sources = $samples = [];
        $recent = static fn (float $at) => $now - $at < self::MAX_AGE;
        $query = static function (int $hour, int $shape) use (&$queries, &$shapes): string {
            $key = $hour . ' ' . $shape;
            $queries[$key] ??= ['timestamp' => self::timestamp($hour), 'connection' => $shapes[$shape][0], 'sql' => $shapes[$shape][1]]
                + self::empty() + ['repeated' => 0, 'max_repeats' => 0];

            return $key;
        };
        $repeats = [];
        foreach ($lines as $line) {
            if ($line[0] === 's') {
                $shapes[] = [$line[1], $line[2]];

                continue;
            }
            $at = $line[1];
            $hour = intdiv((int) $at, 3600) * 3600;
            if (! $recent($hour)) {
                continue;
            }
            switch ($line[0]) {
                case 'q':
                    foreach ($line[2] as $total) {
                        if (! isset($shapes[$total[0]])) {
                            continue;
                        }
                        $connection = $shapes[$total[0]][0];
                        $minutes[$at . ' ' . $connection] ??= ['timestamp' => self::timestamp($at), 'connection' => $connection] + self::empty();
                        self::add($queries[$query($hour, $total[0])], $total);
                        self::add($minutes[$at . ' ' . $connection], $total);
                    }
                    break;
                case 'r':
                    $repeats[] = [$hour, $line[2], $line[3]];
                    break;
                case 'e':
                    [, , $kind, $name, $count, $us] = $line;
                    $key = $hour . ' ' . $kind . ' ' . $name;
                    if (! isset($sources[$key]) && count($sources) >= self::MAX_SOURCES) {
                        [$kind, $name] = ['', SqlShape::OTHER];
                        $key = $hour . '  ' . $name;
                    }
                    $sources[$key] ??= ['timestamp' => self::timestamp($hour), 'kind' => $kind, 'name' => $name, 'runs' => 0, 'queries' => 0, 'total_us' => 0, 'max_queries' => 0];
                    $sources[$key]['runs']++;
                    $sources[$key]['queries'] += $count;
                    $sources[$key]['total_us'] += $us;
                    $sources[$key]['max_queries'] = max($sources[$key]['max_queries'], $count);
                    break;
                case 'x':
                    [, , $shape, $kind, $us, $times, $origin, $sourceKind, $source, $id] = $line;
                    if (isset($shapes[$shape]) && count($samples[$kind][$shape] ?? []) < self::SAMPLES_PER_SHAPE && count($samples[$kind] ?? []) <= self::MAX_SAMPLES) {
                        $samples[$kind][$shape][] = [
                            'timestamp' => self::timestamp($at), 'kind' => $kind, 'connection' => $shapes[$shape][0], 'sql' => $shapes[$shape][1],
                            'duration_us' => $us, 'times' => $times,
                        ] + array_filter(['origin' => $origin, 'source_kind' => $sourceKind, 'source' => $source, 'correlation_id' => $id], static fn (string $v) => $v !== '');
                    }
            }
        }
        // A long command's repeats are noted in its last hour, where the
        // query itself may not have run any more.
        foreach ($repeats as [$hour, $shape, $times]) {
            while (! isset($queries[$hour . ' ' . $shape]) && $recent($hour)) {
                $hour -= 3600;
            }
            if ($recent($hour)) {
                $total = &$queries[$hour . ' ' . $shape];
                $total['repeated']++;
                $total['max_repeats'] = max($total['max_repeats'], $times);
                unset($total);
            }
        }

        return [array_values($queries), array_values($minutes), array_values($sources), self::choose($samples)];
    }

    /** The examples to send: one of each shape and kind before a second of any. */
    private static function choose(array $samples): array
    {
        $chosen = [];
        for ($i = 0; $i < self::SAMPLES_PER_SHAPE; $i++) {
            foreach (['slow', 'repeated'] as $kind) {
                foreach ($samples[$kind] ?? [] as $list) {
                    if (isset($list[$i])) {
                        $chosen[] = $list[$i];
                    }
                    if (count($chosen) >= self::MAX_SAMPLES) {
                        return $chosen;
                    }
                }
            }
        }

        return $chosen;
    }

    private static function empty(): array
    {
        return ['count' => 0, 'total_us' => 0, 'max_us' => 0, 'buckets' => array_fill(0, count(self::BUCKETS) + 1, 0)];
    }

    /** @param list<int> $by see drain() */
    private static function add(array &$total, array $by): void
    {
        $us = $by[1];
        $total['count'] += $by[2] ?? 1;
        $total['total_us'] += $us;
        $total['max_us'] = max($total['max_us'], $by[3] ?? $us);
        if (! isset($by[2])) {
            $total['buckets'][self::bucket($us)]++;
        }
        for ($i = 4; isset($by[$i + 1]); $i += 2) {
            $total['buckets'][$by[$i]] += $by[$i + 1];
        }
    }

    private static function timestamp(float $at): string
    {
        return \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $at), new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
