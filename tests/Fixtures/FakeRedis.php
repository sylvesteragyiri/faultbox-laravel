<?php

namespace Faultbox\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Redis\Factory;

/** The few Redis reads the queue sizes need, so the tests run without a Redis server. */
final class FakeRedis implements Factory
{
    /** @var array<string, list<string>> */
    public array $lists = [];

    /** @var array<string, array<string, int>> member => score */
    public array $sets = [];

    public bool $down = false;

    public function connection($name = null)
    {
        return $this;
    }

    public function isCluster(): bool
    {
        return false;
    }

    public function push(string $queue, array $payload): void
    {
        $this->lists["queues:$queue"][] = json_encode($payload);
    }

    public function llen(string $key): int
    {
        if ($this->down) {
            throw new \RuntimeException('Connection refused');
        }

        return count($this->lists[$key] ?? []);
    }

    public function lrange(string $key, int $from, int $to): array
    {
        return array_slice($this->lists[$key] ?? [], $from, $to - $from + 1);
    }

    public function zcard(string $key): int
    {
        return count($this->sets[$key] ?? []);
    }

    public function zcount(string $key, string $min, string $max): int
    {
        return count($this->upTo($key, $max));
    }

    public function zrangebyscore(string $key, string $min, string $max, array $options): array
    {
        return array_slice($this->upTo($key, $max), $options['limit']['offset'], $options['limit']['count'], true);
    }

    private function upTo(string $key, string $max): array
    {
        $set = array_filter($this->sets[$key] ?? [], static fn (int $score) => $score <= (int) $max);
        asort($set);

        return $set;
    }
}
