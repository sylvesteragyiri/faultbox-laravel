<?php

namespace Faultbox\Laravel\Support;

use Faultbox\Laravel\OutgoingMonitor;

/**
 * Pools outgoing call totals and samples across processes (FilePool), so
 * they're sent about once a minute per machine. After a failed call the pool
 * goes out sooner, so an outage shows up within seconds, but still never more
 * than once every URGENT seconds.
 */
final class OutgoingPool
{
    /** Host and period pairs in the pool; the rest are counted under (other). */
    private const MAX_TOTALS = 300;

    /** Samples in the pool, so one failing host can't fill it. */
    private const MAX_SAMPLES = 50;

    /** Seconds between sends while calls are failing. */
    public const URGENT = 10.0;

    private readonly FilePool $pool;

    public function __construct(string $path, private readonly float $interval)
    {
        $this->pool = new FilePool($path);
    }

    /**
     * Adds what one flush counted. Returns the whole pool when it's due (and
     * empties it), empty lists otherwise.
     *
     * @param  array{totals: array<string, array>, samples: list<array>}  $new
     * @return array{totals: array<string, array>, samples: list<array>}
     *
     * @throws \RuntimeException when the pool file can't be used
     */
    public function add(array $new, float $now): array
    {
        if ($this->interval <= 0) {
            return $new; // pooling off: send with every flush
        }
        $data = $this->pool->update($now, static function (array $data) use ($new): array {
            $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];
            $samples = is_array($data['samples'] ?? null) ? $data['samples'] : [];
            foreach ($new['totals'] as $total) {
                OutgoingMonitor::addTotal($totals, $total, self::MAX_TOTALS);
            }
            foreach ($new['samples'] as $sample) {
                OutgoingMonitor::addSample($samples, $sample, self::MAX_SAMPLES);
            }

            return ['totals' => $totals, 'samples' => $samples];
        }, fn (array $data): float => self::failing($data['totals']) ? min(self::URGENT, $this->interval) : $this->interval);

        return $data ?? ['totals' => [], 'samples' => []];
    }

    /** @param array<string, array> $totals */
    private static function failing(array $totals): bool
    {
        foreach ($totals as $total) {
            foreach (OutgoingMonitor::FAILURES as $outcome) {
                if (($total[$outcome] ?? 0) > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
