<?php

namespace Faultbox\Laravel\Support;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;

/**
 * Worker records in one of the app's cache stores (FAULTBOX_OCTANE_STORE),
 * for apps whose scheduler runs on another machine than Octane. Uses the
 * store itself and not the repository, so it fires no cache events.
 */
final class CacheOctaneStore implements OctaneStore
{
    /** Seconds a record outlives its worker's last write. */
    private const TTL = 86_400;

    /** @var array<string, int> when this process last listed a worker */
    private array $listedAt = [];

    public function __construct(private readonly Store $store, private readonly string $prefix)
    {
    }

    public function put(string $id, array $record): void
    {
        if (! $this->store->put($this->prefix . $id, $record, self::TTL)) {
            throw new \RuntimeException('The Octane worker record cannot be stored.');
        }
        // Listed again every hour: a worker idle for longer than TTL was
        // dropped from the list, and must come back when it's used again.
        if (Uuid::valid($id) && time() - ($this->listedAt[$id] ?? 0) >= 3600) {
            $this->index(static fn (array $ids): array => array_values(array_unique([...$ids, $id])));
            $this->listedAt[$id] = time();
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
