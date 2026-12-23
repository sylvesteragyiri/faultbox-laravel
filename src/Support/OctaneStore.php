<?php

namespace Faultbox\Laravel\Support;

/**
 * Where Octane workers leave notes about themselves for faultbox:flush, which
 * runs in another process: one record per worker, written only by that
 * worker, so workers never wait for each other.
 */
interface OctaneStore
{
    /** @throws \RuntimeException when the record can't be written */
    public function put(string $id, array $record): void;

    public function get(string $id): ?array;

    /** @return array<string, array> every worker's record, by worker ID */
    public function all(): array;

    public function forget(string $id): void;
}
