<?php

namespace Faultbox\Laravel;

use Illuminate\Http\Request;

/**
 * Counts the HTTP requests the app answers, per route: how many, how they
 * ended and how long they took, plus a few examples of the failed, slow and
 * ordinary ones. This runs on every request, so before the response goes out
 * it only notes the request in memory. Afterwards the note is appended to a
 * file shared by the machine's processes (Support\RequestPool); whichever
 * process finds a minute has passed adds the notes up and sends the totals.
 *
 * Only the method, route pattern (/bookings/{id}), status, duration, time and
 * correlation ID leave the app, and for an example its controller and what it
 * spent its time on (BreakdownMonitor): never the URL, its parameters,
 * headers, the body or the user.
 */
final class RequestMonitor
{
    /** The route of requests that matched none, or were turned away before routing. */
    public const NOT_FOUND = '(not found)';

    /** Routes past MAX_ROUTES, and patterns the server wouldn't accept. */
    public const OTHER = '(other)';

    /** Laravel's health check. */
    public const DEFAULT_IGNORE = ['/up'];

    /** The server rejects anything older than 24 hours; stop a little short of it. */
    private const MAX_AGE = 86_400 - 600;

    /** Distinct routes and hours per send, the most the server keeps in a day. */
    private const MAX_ROUTES = 2_000;

    private const MAX_SAMPLES = 50;

    private const SAMPLES_PER_ROUTE = 5;

    /** How long, and how many, a long-lived worker keeps notes before it writes them to the file. */
    private const HOLD_SECONDS = 10.0;

    private const HOLD_COUNT = 500;

    /** @var list<array> [time, method, route, status, ms] and, for an example, its kind, correlation ID and breakdown */
    private array $notes = [];

    /** When Octane received the current request. */
    private ?float $started = null;

    private bool $longLived = false;

    /**
     * @param float $sampleRate share of ordinary requests kept as examples, 0 to 1
     * @param list<string> $ignore route URIs or names not to count; * is a wildcard
     * @param \Closure(): float $clock
     * @param \Closure(): ?string $correlationId the current request's
     * @param (\Closure(): ?array)|null $breakdown what the current request spent its time on
     */
    public function __construct(
        private readonly int $slowMs,
        private readonly float $sampleRate,
        private readonly array $ignore,
        private readonly \Closure $clock,
        private readonly \Closure $correlationId,
        private readonly ?\Closure $breakdown = null,
    ) {
    }

    /** Octane received a request. Without this, the start is passed to handled(). */
    public function started(): void
    {
        $this->longLived = true;
        $this->started = ($this->clock)();
    }

    public function ended(): void
    {
        $this->started = null;
    }

    /**
     * The app has a response. A streamed one is measured until here, not
     * until the stream ends.
     *
     * @param \Closure(): float $start when the request started, if Octane didn't say
     */
    public function handled(Request $request, int $status, \Closure $start): void
    {
        $route = self::route($request, $this->ignore);
        if ($route === null) {
            return;
        }
        [$method, $pattern] = $route;
        $now = ($this->clock)();
        $ms = max(0, (int) round(($now - ($this->started ?? $start())) * 1000));
        $note = [round($now, 3), $method, $pattern, $status, $ms];
        $kind = match (true) {
            $status >= 500 => 'failed',
            $ms >= $this->slowMs => 'slow',
            $this->sampleRate > 0 && mt_rand() / mt_getrandmax() <= $this->sampleRate => 'sampled',
            default => null,
        };
        if ($kind !== null) {
            $id = ($this->correlationId)();
            array_push($note, $kind, is_string($id) ? mb_strcut($id, 0, 200) : '');
            $breakdown = $this->breakdown === null ? null : ($this->breakdown)();
            if ($breakdown !== null) {
                $action = self::action($request);
                $note[] = ($action === null ? [] : ['action' => $action]) + $breakdown;
            }
        }
        $this->notes[] = $note;
    }

    /** The controller and method that answered, such as App\Http\Controllers\BookingController@show, or Closure. */
    private static function action(Request $request): ?string
    {
        $route = $request->route();
        $action = is_object($route) ? ltrim((string) $route->getActionName(), '\\') : '';

        return strlen($action) <= 255 && preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*(@[A-Za-z_][A-Za-z0-9_]*)?$/D', $action) === 1 ? $action : null;
    }

    /**
     * @internal A request's method and route pattern, or null when it isn't
     * counted. The method is empty when the pattern isn't a route.
     *
     * @param  list<string>  $ignore route URIs or names; * is a wildcard
     * @return array{0: string, 1: string}|null
     */
    public static function route(Request $request, array $ignore): ?array
    {
        $method = strtoupper($request->getMethod());
        if ($method === 'OPTIONS') {
            return null;
        }
        $route = $request->route();
        if (! is_object($route)) {
            return ['', self::NOT_FOUND];
        }
        if (self::ignored($ignore, $route->uri(), $route->getName())) {
            return null;
        }
        $pattern = self::pattern($route->getDomain(), $route->uri());

        return [match (true) {
            $pattern === self::OTHER => '',
            $method === 'HEAD' => 'GET',
            default => $method,
        }, $pattern];
    }

    /**
     * What was noted since the last drain. A long-lived worker holds on to
     * it for a few seconds, so that it doesn't open the file on every request.
     *
     * @return list<array>
     */
    public function drain(bool $force = false): array
    {
        if ($this->longLived && ! $force && $this->notes !== [] && count($this->notes) < self::HOLD_COUNT
            && ($this->clock)() - $this->notes[0][0] < self::HOLD_SECONDS) {
            return [];
        }
        $notes = $this->notes;
        $this->notes = [];

        return $notes;
    }

    /**
     * Adds notes up to what the API takes: totals per route and hour, totals
     * per minute for the whole app, and examples. Notes too old for the
     * server are left out: one would make it reject the whole batch.
     *
     * @param  iterable<array>  $notes
     * @return array{0: list<array>, 1: list<array>, 2: list<array>}
     */
    public static function items(iterable $notes, float $now): array
    {
        $routes = $minutes = $samples = [];
        foreach ($notes as $note) {
            if (! is_array($note) || count($note) < 5) {
                continue; // a line cut short by a full disk
            }
            [$at, $method, $route, $status, $ms] = $note;
            $hour = intdiv((int) $at, 3600) * 3600;
            if ($now - $hour >= self::MAX_AGE) {
                continue;
            }
            $key = $hour . ' ' . $method . ' ' . $route;
            if (! isset($routes[$key]) && count($routes) >= self::MAX_ROUTES && $method !== '') {
                [$method, $route] = ['', self::OTHER];
                $key = $hour . '  ' . $route;
            }
            $routes[$key] ??= ['timestamp' => self::timestamp($hour), 'method' => $method, 'route' => $route] + self::empty();
            self::count($routes[$key], $status, $ms);
            $minute = intdiv((int) $at, 60) * 60;
            $minutes[$minute] ??= ['timestamp' => self::timestamp($minute)] + self::empty();
            self::count($minutes[$minute], $status, $ms);

            $kind = $note[5] ?? null;
            if ($kind !== null && count($samples[$kind][$key] ?? []) < self::SAMPLES_PER_ROUTE && count($samples[$kind] ?? []) <= self::MAX_SAMPLES) {
                $sample = ['timestamp' => self::timestamp($at), 'method' => $method, 'route' => $route, 'status' => $status, 'kind' => $kind, 'duration_ms' => $ms];
                if (($note[6] ?? '') !== '') {
                    $sample['correlation_id'] = $note[6];
                }
                if (is_array($note[7] ?? null)) {
                    $sample['breakdown'] = $note[7];
                }
                $samples[$kind][$key][] = $sample;
            }
        }

        return [array_values($routes), array_values($minutes), self::choose($samples)];
    }

    /**
     * The examples to send: failures first, then slow ones, one of each
     * route before a second of any.
     *
     * @param array<string, array<string, list<array>>> $samples by kind and route
     */
    private static function choose(array $samples): array
    {
        $chosen = $perRoute = [];
        foreach (['failed', 'slow', 'sampled'] as $kind) {
            for ($i = 0; $i < self::SAMPLES_PER_ROUTE; $i++) {
                foreach ($samples[$kind] ?? [] as $key => $list) {
                    if (count($chosen) >= self::MAX_SAMPLES) {
                        return $chosen;
                    }
                    if (isset($list[$i]) && ($perRoute[$key] ?? 0) < self::SAMPLES_PER_ROUTE) {
                        $chosen[] = $list[$i];
                        $perRoute[$key] = ($perRoute[$key] ?? 0) + 1;
                    }
                }
            }
        }

        return $chosen;
    }

    private static function empty(): array
    {
        return ['ok' => 0, 'client_error' => 0, 'server_error' => 0, 'total_ms' => 0, 'max_ms' => 0, 'buckets' => array_fill(0, OutgoingMonitor::BUCKET_COUNT, 0)];
    }

    private static function count(array &$total, int $status, int $ms): void
    {
        $total[$status >= 500 ? 'server_error' : ($status >= 400 ? 'client_error' : 'ok')]++;
        $total['total_ms'] += $ms;
        $total['max_ms'] = max($total['max_ms'], $ms);
        $total['buckets'][OutgoingMonitor::bucket($ms)]++;
    }

    private static function ignored(array $ignore, string $uri, ?string $name): bool
    {
        foreach ($ignore as $pattern) {
            if (fnmatch(ltrim($pattern, '/'), ltrim($uri, '/'), FNM_NOESCAPE) || ($name !== null && fnmatch($pattern, $name, FNM_NOESCAPE))) {
                return true;
            }
        }

        return false;
    }

    /** The route as the server takes it: its domain, when it has one, and its pattern. */
    private static function pattern(?string $domain, string $uri): string
    {
        $pattern = $domain . '/' . ltrim($uri, '/');

        return strlen($pattern) <= 255
            && preg_match('~^([A-Za-z0-9._-]|\{[A-Za-z0-9_]+\})*(:\d{1,5})?/([^\s\p{C}?#{}\\\\]|\{[\p{L}0-9_:]+\??\})*$~uD', $pattern) === 1
                ? $pattern : self::OTHER;
    }

    private static function timestamp(float $at): string
    {
        return \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $at), new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
