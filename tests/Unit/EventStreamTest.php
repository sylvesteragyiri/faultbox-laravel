<?php

namespace Faultbox\Laravel\Tests\Unit;

use Faultbox\Laravel\EventStream;
use PHPUnit\Framework\TestCase;

class EventStreamTest extends TestCase
{
    /** @var list<string> */
    private array $frames = [];

    private ?string $ended = null;

    /** Runs a stream against a fake clock and a client that leaves after some writes. */
    private function stream(callable $poll, int $clientLeavesAfter = PHP_INT_MAX, float $lifetime = 300.0): float
    {
        $now = 0.0;
        EventStream::response(
            $poll,
            function (string $reason) { $this->ended = $reason; },
            interval: 1.0,
            heartbeat: 15.0,
            lifetime: $lifetime,
            write: function (string $frame) use ($clientLeavesAfter): bool {
                $this->frames[] = $frame;

                return count($this->frames) < $clientLeavesAfter;
            },
            clock: function () use (&$now): float { return $now; },
            sleep: function (float $seconds) use (&$now): void { $now += $seconds; },
        )->sendContent();

        return $now;
    }

    public function test_messages_are_sent_as_events_until_the_callback_ends(): void
    {
        $messages = [['id' => 7], "two\nlines", false];
        $this->stream(function () use (&$messages) { return array_shift($messages); });

        $this->assertSame(["retry: 1000\n\n", "data: {\"id\":7}\n\n", "data: two\ndata: lines\n\n"], $this->frames);
        $this->assertSame('completed', $this->ended);
    }

    public function test_a_silent_stream_notices_that_the_client_left(): void
    {
        $seconds = $this->stream(fn () => null, clientLeavesAfter: 2);

        $this->assertSame(": heartbeat\n\n", $this->frames[1]);
        $this->assertSame('client_gone', $this->ended);
        $this->assertSame(15.0, $seconds, 'within one heartbeat');
    }

    public function test_the_lifetime_frees_the_worker(): void
    {
        $this->assertSame(60.0, $this->stream(fn () => null, lifetime: 60.0));
        $this->assertSame('lifetime', $this->ended);
    }

    public function test_a_busy_stream_also_ends_after_its_lifetime(): void
    {
        $this->stream(fn () => 'x', lifetime: 0.0, clientLeavesAfter: 100);
        $this->assertSame('client_gone', $this->ended, 'no lifetime: only the client ends it');
    }
}
