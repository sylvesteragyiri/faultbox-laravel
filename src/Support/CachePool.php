<?php

namespace Faultbox\Laravel\Support;

/**
 * Pools cache totals across processes (FilePool), so they're sent at most
 * once per interval instead of once per request: with sessions in the cache,
 * every request would otherwise send a batch.
 */
final class CachePool
{
    /** Distinct store and pattern pairs in the pool; the rest go under (other). */
    private const MAX_KEYS = 500;

    private const COUNTERS = ['hits', 'misses', 'writes', 'deletes', 'failures'];

    private readonly FilePool $pool;

    public function __construct(
        string $path,
        private readonly float $interval,
        private readonly string $other,
    ) {
        $this->pool = new FilePool($path);
    }

    /**
     * Adds totals to the pool. Returns the whole pool when it's due (and
     * empties it), an empty list otherwise.
     *
     * @param  list<array{store: string, key: string, hits: int, misses: int, writes: int, deletes: int, failures: int}>  $counts
     * @return list<array{store: string, key: string, hits: int, misses: int, writes: int, deletes: int, failures: int}>
     *
     * @throws \RuntimeException when the pool file can't be used
     */
    public function add(array $counts, float $now): array
    {
        if ($this->interval <= 0) {
            return $counts; // pooling off: send with every flush
        }
        $data = $this->pool->update($now, function (array $data) use ($counts): array {
            $data = ['counts' => is_array($data['counts'] ?? null) ? $data['counts'] : []];
            foreach ($counts as $count) {
                $this->merge($data['counts'], $count);
            }

            return $data;
        }, fn (): float => $this->interval);

        return array_values($data['counts'] ?? []);
    }

    private function merge(array &$pool, array $count): void
    {
        $id = $count['store'] . "\0" . $count['key'];
        if (! isset($pool[$id]) && count($pool) >= self::MAX_KEYS) {
            $count['key'] = $this->other;
            $id = $count['store'] . "\0" . $count['key'];
        }
        if (! isset($pool[$id])) {
            $pool[$id] = ['store' => $count['store'], 'key' => $count['key']] + array_fill_keys(self::COUNTERS, 0);
        }
        foreach (self::COUNTERS as $counter) {
            $pool[$id][$counter] += (int) ($count[$counter] ?? 0);
        }
    }
}
