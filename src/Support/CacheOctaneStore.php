<?php

namespace Faultbox\Laravel\Support;

use Faultbox\Laravel\OctaneMonitor;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;

/**
 * Worker records in one of the app's cache stores (FAULTBOX_OCTANE_STORE),
 * for apps whose scheduler runs on another machine than Octane. Uses the
 * store itself and not the repository, so it fires no cache events.
 *
 * A cache can be emptied at any time (cache:clear, a Redis restart), and an
 * idle worker wouldn't notice. So each worker also keeps a copy of its record
 * in a local directory. Once a minute, a worker that is in use puts back what
 * the cache lost of the workers in its process.
 */
final class CacheOctaneStore implements OctaneStore
{
    /** Seconds a record outlives its worker's last write. */
    private const TTL = 86_400;

    /** Seconds between a worker's looks at the list. */
    private const CHECK_EVERY = 60.0;

    private readonly FileOctaneStore $copies;

    /** @var array<string, float> when a worker last looked at the list */
    private array $checkedAt = [];

    /**
     * @param string $directory for the copies; only this machine's workers may share it
     * @param \Closure(): float $clock
     */
    public function __construct(
        private readonly Store $store,
        private readonly string $prefix,
        private readonly string $directory,
        private readonly \Closure $clock,
    ) {
        $this->copies = new FileOctaneStore($directory);
    }

    public function put(string $id, array $record): void
    {
        $worker = Uuid::valid($id); // the watchdog has a record too
        if ($worker) {
            $this->copy($id, $record); // first, so it's there even if the cache is down
        }
        if (! $this->store->put($this->prefix . $id, $record, self::TTL)) {
            throw new \RuntimeException('The Octane worker record cannot be stored.');
        }
        if ($worker) {
            $this->repair($id);
        }
    }

    public function get(string $id): ?array
    {
        $record = $this->store->get($this->prefix . $id);

        return is_array($record) ? $record : null;
    }

    public function all(): array
    {
        $records = $gone = [];
        foreach ($this->ids() as $id) {
            if (($record = $this->get($id)) !== null) {
                $records[$id] = $record;
            } else {
                $gone[] = $id;
            }
        }
        if ($gone !== []) {
            $this->index(static fn (array $ids): array => array_values(array_diff($ids, $gone)));
        }

        return $records;
    }

    public function forget(string $id): void
    {
        $this->store->forget($this->prefix . $id); // all() drops it from the index
    }

    /** Keeps the local copy of a running worker's record. Deletes it when the worker ends. */
    private function copy(string $id, array $record): void
    {
        try {
            if (($record['state'] ?? '') === 'running') {
                $this->copies->put($id, $record);

                return;
            }
            $lock = $this->lock(); // waits for a restore() of the copy, which the caller then overwrites
            $this->copies->forget($id);
            if ($lock !== null) {
                fclose($lock);
            }
        } catch (\Throwable) {
            // Without a copy the worker can still list itself.
        }
    }

    /**
     * Once a minute, lists this worker and its siblings again if they are
     * missing from the list, and restores the siblings' lost records.
     */
    private function repair(string $id): void
    {
        $now = ($this->clock)();
        if ($now - ($this->checkedAt[$id] ?? -INF) < self::CHECK_EVERY) {
            return;
        }
        $this->checkedAt[$id] = $now;
        try {
            $siblings = $this->siblings($id, $now);
            $listed = $this->ids();
            $missing = in_array($id, $listed, true) ? [] : [$id];
            foreach (array_diff($siblings, $listed) as $sibling) {
                if ($this->restore($sibling)) {
                    $missing[] = $sibling;
                }
            }
            if ($missing !== []) {
                $this->index(static fn (array $ids): array => array_values(array_unique([...$ids, ...$missing])));
            }
        } catch (\Throwable) {
            // The worker's own record is stored. Tried again in a minute.
        }
    }

    /**
     * The other workers of this process that have a copy. Also deletes copies
     * left by processes that are gone; where that can't be looked up (another
     * host, or no /proc), those as old as an expired record.
     *
     * @return list<string>
     */
    private function siblings(string $id, float $now): array
    {
        $host = OctaneMonitor::host();
        $process = OctaneMonitor::process(getmypid() ?: 0);
        $siblings = [];
        foreach ($this->copies->all() as $other => $copy) {
            if ($other === $id) {
                continue;
            }
            $theirs = $copy['process'] ?? null;
            $known = $process !== null && $theirs !== null && ($copy['host'] ?? null) === $host;
            if ($known && $theirs === $process) {
                $siblings[] = $other;
            } elseif ($known ? OctaneMonitor::process((int) $theirs) !== $theirs : $now - (float) ($copy['seen'] ?? 0) > self::TTL) {
                $this->copies->forget($other);
            }
        }

        return $siblings;
    }

    /**
     * Puts a sibling's record back if the cache lost it. False when the
     * sibling has ended. The local lock keeps it from ending between the
     * reading of its copy and the write, which would bring it back for good.
     */
    private function restore(string $id): bool
    {
        if (($lock = $this->lock()) === null) {
            return false;
        }
        try {
            $copy = $this->copies->get($id);
            if (($copy['state'] ?? '') !== 'running') {
                return false;
            }
            $key = $this->prefix . $id;
            // add() can't overwrite what the sibling writes meanwhile. Every
            // Laravel store that machines can share has it.
            if (method_exists($this->store, 'add')) {
                $this->store->add($key, $copy, self::TTL);
            } elseif ($this->store->get($key) === null) {
                $this->store->put($key, $copy, self::TTL);
            }

            return true;
        } finally {
            fclose($lock);
        }
    }

    /** @return resource|null a lock between this machine's workers, held until it's closed */
    private function lock(): mixed
    {
        $handle = @fopen($this->directory . DIRECTORY_SEPARATOR . 'lock', 'c');

        return $handle !== false && flock($handle, LOCK_EX) ? $handle : null;
    }

    /** @return list<string> */
    private function ids(): array
    {
        $ids = $this->store->get($this->prefix . 'index');

        return is_array($ids) ? $ids : [];
    }

    /** Changes the list of workers. Workers start together, so it's locked where the store can. */
    private function index(\Closure $change): void
    {
        $update = fn () => $this->store->forever($this->prefix . 'index', $change($this->ids()));
        $this->store instanceof LockProvider
            ? $this->store->lock($this->prefix . 'lock', 5)->block(2, $update)
            : $update();
    }
}
