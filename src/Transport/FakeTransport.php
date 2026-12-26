<?php

namespace Faultbox\Laravel\Transport;

use PHPUnit\Framework\Assert as PHPUnit;

/**
 * Records payloads instead of sending them. Returned by Faultbox::fake() for
 * use in your own application's tests.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{path: string, payload: array}> */
    private array $sent = [];

    /** @param int|\Closure(string, array): Response $respond */
    public function __construct(private int|\Closure $respond = 202)
    {
    }

    public function send(string $path, array $payload): Response
    {
        $this->sent[] = ['path' => $path, 'payload' => $payload];

        return $this->respond instanceof \Closure
            ? ($this->respond)($path, $payload)
            : new Response($this->respond, '{"status":"accepted"}');
    }

    /** @return list<array> payloads, optionally only those sent to $path */
    public function sent(?string $path = null): array
    {
        return array_values(array_map(
            static fn (array $s) => $s['payload'],
            array_filter($this->sent, static fn (array $s) => $path === null || $s['path'] === $path),
        ));
    }

    /** @return list<array> exception and message events */
    public function events(): array
    {
        return $this->sent('/api/v1/events');
    }

    /** @return list<array> queue failure events */
    public function queueFailures(): array
    {
        return $this->sent('/api/v1/queue-failures');
    }

    /** @return list<array> telemetry batches (notifications, mails, commands) */
    public function telemetryBatches(): array
    {
        return $this->sent('/api/v1/telemetry');
    }

    /** @return list<array> telemetry batches that contain notifications */
    public function notificationBatches(): array
    {
        return array_values(array_filter($this->telemetryBatches(), static fn (array $b) => ! empty($b['notifications'])));
    }

    /** @return list<array> every notification item, across batches */
    public function notifications(): array
    {
        return $this->telemetryItems('notifications');
    }

    /** @return list<array> every mail item, across batches */
    public function mails(): array
    {
        return $this->telemetryItems('mails');
    }

    /** @return list<array> every command run, across batches */
    public function commands(): array
    {
        return $this->telemetryItems('commands');
    }

    /** @return list<array> every scheduled task run and skip, across batches */
    public function scheduledRuns(): array
    {
        return $this->telemetryItems('scheduled_runs');
    }

    /** @return list<array> the schedule, as sent, across batches */
    public function scheduledTasks(): array
    {
        return $this->telemetryItems('scheduled_tasks');
    }

    /** @return list<array> the jobs waiting per queue, across batches */
    public function queueSizes(): array
    {
        return $this->telemetryItems('queue_sizes');
    }

    /** @return list<array> what queue workers reported about themselves, across batches */
    public function queueWorkers(): array
    {
        return $this->telemetryItems('queue_workers');
    }

    /** @return list<array> cache totals per store and key pattern, across batches */
    public function cache(): array
    {
        return $this->telemetryItems('cache');
    }

    /** @return list<array> outgoing-call totals per host and 5-minute period, across batches */
    public function outgoing(): array
    {
        return $this->telemetryItems('outgoing');
    }

    /** @return list<array> slow and failed outgoing calls, across batches */
    public function outgoingSamples(): array
    {
        return $this->telemetryItems('outgoing_samples');
    }

    /** @return list<array> request totals per route and hour, across batches */
    public function requests(): array
    {
        return $this->telemetryItems('requests');
    }

    /** @return list<array> request totals per minute for the whole app, across batches */
    public function requestMinutes(): array
    {
        return $this->telemetryItems('request_minutes');
    }

    /** @return list<array> example requests, across batches */
    public function requestSamples(): array
    {
        return $this->telemetryItems('request_samples');
    }

    /** @return list<array> query totals per statement and hour, across batches */
    public function queries(): array
    {
        return $this->telemetryItems('queries');
    }

    /** @return list<array> query totals per connection and minute, across batches */
    public function queryMinutes(): array
    {
        return $this->telemetryItems('query_minutes');
    }

    /** @return list<array> how many queries each route, job and command ran, across batches */
    public function querySources(): array
    {
        return $this->telemetryItems('query_sources');
    }

    /** @return list<array> slow and repeated queries, across batches */
    public function querySamples(): array
    {
        return $this->telemetryItems('query_samples');
    }

    /** @return list<array> the Octane reports of faultbox:flush */
    public function octane(): array
    {
        return array_values(array_filter(array_column($this->telemetryBatches(), 'octane')));
    }

    private function telemetryItems(string $list): array
    {
        return array_merge([], ...array_map(static fn (array $b) => $b[$list] ?? [], $this->telemetryBatches()));
    }

    public function assertSent(?callable $filter = null, ?int $times = null): void
    {
        $matching = array_filter($this->sent(), $filter ?? static fn () => true);
        $times === null
            ? PHPUnit::assertNotEmpty($matching, 'Expected Faultbox to send an event, but none matched.')
            : PHPUnit::assertCount($times, $matching, "Expected Faultbox to send {$times} matching event(s).");
    }

    public function assertNothingSent(): void
    {
        PHPUnit::assertEmpty($this->sent, 'Faultbox sent ' . count($this->sent) . ' event(s): ' . json_encode(array_column($this->sent, 'path')));
    }

    public function assertExceptionSent(string $class): void
    {
        $this->assertSent(static fn (array $p) => ($p['exception']['type'] ?? null) === $class);
    }

    public function reset(): void
    {
        $this->sent = [];
    }
}
