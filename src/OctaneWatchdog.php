<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\OctaneStore;

/**
 * Turns the workers' records (OctaneMonitor) into one report a minute. Runs in
 * faultbox:flush, outside the workers, so it also works when every worker is
 * busy or gone.
 */
final class OctaneWatchdog
{
    /** The server refuses older timestamps. */
    private const MAX_AGE = 23 * 3600;

    private const STATE = 'watchdog';

    /** @var list<string> workers to forget once their end is reported */
    private array $finished = [];

    /** @var array<string, float> per worker, the last sample or ended request already reported */
    private array $reported = [];

    public function __construct(private readonly OctaneStore $store)
    {
    }

    /**
     * The "octane" part of a telemetry batch, or null without workers. Call
     * delivered() once the server has it; until then the same items are
     * reported again, and the server stores each one once.
     */
    public function report(float $now): ?array
    {
        $before = $this->store->get(self::STATE)['reported'] ?? [];
        $this->finished = $this->reported = [];
        $report = ['workers' => [], 'samples' => [], 'requests' => [], 'saturation' => []];
        $hosts = [];

        foreach ($this->store->all() as $id => $record) {
            if ($now - (float) ($record['seen'] ?? 0) > self::MAX_AGE && ($record['state'] ?? '') !== 'running') {
                $this->store->forget($id);

                continue;
            }
            $record = self::withKilled($record, $now);
            $running = $record['state'] === 'running';
            $current = $record['current'] ?? null;
            $host = (string) $record['host'];

            $report['workers'][] = array_filter([
                'id' => $id,
                'host' => $host,
                'state' => $running ? ($current === null ? 'idle' : 'busy') : $record['state'],
                'reason' => $record['reason'] ?? null,
                'started_at' => self::time($record['started']),
                'active_at' => self::time($record['seen']),
                'requests' => (int) $record['requests'],
                'streams' => (int) $record['streams'],
                'memory' => (int) $record['memory'],
            ], static fn ($v) => $v !== null);

            $since = (float) ($before[$id] ?? 0);
            $last = $since;
            foreach ($record['samples'] as $s) {
                if ($s['at'] > $since && $now - $s['at'] < self::MAX_AGE) {
                    $report['samples'][] = ['worker_id' => $id, 'timestamp' => self::time($s['at']), 'memory' => (int) $s['memory'], 'requests' => (int) $s['requests']];
                    $last = max($last, $s['at']);
                }
            }
            foreach ($record['ended'] as $r) {
                if ($r['at'] > $since && $now - $r['at'] < self::MAX_AGE) {
                    $report['requests'][] = self::request($id, $host, $r, $r['at'], $r['end']);
                    $last = max($last, $r['at']);
                }
            }
            if ($running) {
                $hosts[$host] ??= ['busy' => 0, 'total' => 0];
                $hosts[$host]['total']++;
                if ($current !== null) {
                    $hosts[$host]['busy']++;
                    if (OctaneMonitor::stuck($current, $now)) {
                        $report['requests'][] = self::request($id, $host, $current, $now, 'running');
                    }
                }
                $this->reported[$id] = $last;
            } else {
                $this->finished[] = $id;
            }
        }
        foreach ($hosts as $host => $count) {
            $report['saturation'][] = ['host' => (string) $host, 'timestamp' => self::time($now)] + $count;
        }

        return $report['workers'] === [] ? null : $report;
    }

    /** The last report arrived: don't repeat it. */
    public function delivered(): void
    {
        $this->store->put(self::STATE, ['reported' => $this->reported]);
        foreach ($this->finished as $id) {
            $this->store->forget($id);
        }
    }

    /**
     * A worker whose process is gone without a word was killed. Only certain
     * on the worker's own machine, and where /proc says when a process started.
     */
    private static function withKilled(array $record, float $now): array
    {
        $process = $record['process'] ?? null;
        if (($record['state'] ?? '') !== 'running' || $process === null || $record['host'] !== OctaneMonitor::host()
            || ! is_dir('/proc/self') || OctaneMonitor::process((int) $process) === $process) {
            return $record;
        }
        if (($current = $record['current'] ?? null) !== null) {
            $record['ended'][] = ['at' => $now, 'end' => 'crashed'] + $current;
            $record['current'] = null;
        }

        return ['state' => 'crashed', 'reason' => 'killed'] + $record;
    }

    private static function request(string $worker, string $host, array $r, float $until, string $end): array
    {
        return array_filter([
            'id' => $r['id'],
            'worker_id' => $worker,
            'host' => $host,
            'method' => $r['method'],
            'route' => $r['route'],
            'user_id' => $r['user'] ?? null,
            'stream' => (bool) $r['stream'],
            'stuck' => OctaneMonitor::stuck($r, $until),
            'end' => $end,
            'started_at' => self::time($r['started']),
            'duration_ms' => max(0, (int) round(($until - $r['started']) * 1000)),
        ], static fn ($v) => $v !== null);
    }

    private static function time(float $at): string
    {
        $ms = (int) round($at * 1000);

        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
    }
}
