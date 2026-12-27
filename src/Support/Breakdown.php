<?php

namespace Faultbox\Laravel\Support;

/**
 * What one request or job has spent its time on so far. See BreakdownMonitor.
 *
 * @internal
 */
final class Breakdown
{
    public int $queries = 0;

    public int $queryUs = 0;

    public int $calls = 0;

    /** @var array<string, array{0: int, 1: int, 2: ?string, 3: int}> count, total time (µs), origin and first start (hrtime) by connection and statement */
    public array $byQuery = [];

    /** @var array<string, array{0: int, 1: int, 2: ?string, 3: int, 4: int}> the same by call, and how many failed */
    public array $byCall = [];

    /** @var list<array{0: int, 1: int}> when calls ran (hrtime), to count those at the same time once */
    public array $spans = [];

    /** How many statements' origins were looked up. */
    public int $origins = 0;

    /** @var array{0: \WeakReference, 1: int, 2: string, 3: ?string}|null the last call that started: its request, start, name and origin */
    public ?array $open = null;

    /** @param object|null $job null for a request */
    public function __construct(public readonly ?object $job = null)
    {
    }
}
