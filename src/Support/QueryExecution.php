<?php

namespace Faultbox\Laravel\Support;

/**
 * The queries of one request, job or command while it runs.
 *
 * @internal
 */
final class QueryExecution
{
    /** request, job or command; null while it isn't known what this is. */
    public ?string $kind = null;

    public string $name = '';

    public string $correlationId = '';

    /** Whether the app asked not to count this one. */
    public bool $ignored = false;

    public int $queries = 0;

    public int $us = 0;

    /** @var array<int, array<string, list<int>>> by minute and shape: count, total and longest time, then a count per bucket used */
    public array $minutes = [];

    /** @var array<string, array{0: int, 1: int}> count and total time by shape */
    public array $shapes = [];

    /** @var array<string, ?string> where the shapes repeated many times came from */
    public array $repeated = [];

    /** @var list<array{0: float, 1: string, 2: int, 3: ?string}> slow queries: time, shape, duration and origin */
    public array $slow = [];

    /** @param object|null $of the job or command input that ends it */
    public function __construct(public readonly ?object $of = null)
    {
    }
}
