<?php

namespace Faultbox\Laravel\Tests\Feature;

use Faultbox\Laravel\Tests\Fixtures\LocalHttpServer;
use Faultbox\Laravel\Tests\TestCase;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * What OutgoingMonitor relies on in Laravel's HTTP client, checked against
 * real sockets. A failure here means Laravel or Guzzle changed, not the SDK.
 */
class HttpClientEventsTest extends TestCase
{
    private static LocalHttpServer $server;

    /** @var list<object> */
    private array $events = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$server = new LocalHttpServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen([RequestSending::class, ResponseReceived::class, ConnectionFailed::class], function (object $e) {
            $this->events[] = $e;
        });
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(static fn (object $e) => class_basename($e), $this->events);
    }

    public function test_every_event_of_a_call_carries_the_same_psr_request(): void
    {
        Http::get(self::$server->url . '/status/200');
        try {
            Http::get('http://' . LocalHttpServer::closedHost());
        } catch (\Throwable) {
        }

        $this->assertSame(['RequestSending', 'ResponseReceived', 'RequestSending', 'ConnectionFailed'], $this->names());
        foreach ([0, 2] as $i) {
            $this->assertSame($this->events[$i]->request->toPsrRequest(), $this->events[$i + 1]->request->toPsrRequest());
        }
        $this->assertNotSame($this->events[2]->request, $this->events[3]->request, "Laravel's own Request can't identify a failed call");
        $this->assertGreaterThan(0, $this->events[1]->response->transferStats->getTransferTime());
    }

    public function test_pooled_calls_overlap_but_can_still_be_matched(): void
    {
        $closed = LocalHttpServer::closedHost();
        Http::pool(fn (Pool $pool) => [
            $pool->get(self::$server->url . '/slow/50'),
            $pool->get("http://$closed/"),
        ]);

        $names = $this->names();
        $this->assertSame(['RequestSending', 'RequestSending'], array_slice($names, 0, 2), 'both start before either ends');
        $this->assertEqualsCanonicalizing(['ResponseReceived', 'ConnectionFailed'], array_slice($names, 2));
        foreach (array_slice($this->events, 2) as $end) {
            $start = $end instanceof ResponseReceived ? $this->events[0] : $this->events[1];
            $this->assertSame($start->request->toPsrRequest(), $end->request->toPsrRequest());
        }
    }

    public function test_a_redirect_starts_each_hop_but_ends_once(): void
    {
        Http::get(self::$server->url . '/redirect/2');

        $this->assertSame(['RequestSending', 'RequestSending', 'RequestSending', 'ResponseReceived'], $this->names());
        $this->assertSame($this->events[2]->request->toPsrRequest(), $this->events[3]->request->toPsrRequest());
        $this->assertLessThan(0.2, $this->events[3]->response->transferStats->getTransferTime(), 'only the last hop is timed');
    }

    public function test_each_retry_is_a_call_with_both_events(): void
    {
        try {
            Http::retry(3, 1)->get(self::$server->url . '/status/503');
        } catch (\Throwable) {
        }

        $this->assertSame(array_merge(...array_fill(0, 3, ['RequestSending', 'ResponseReceived'])), $this->names());
    }

    public function test_faked_calls_have_no_transfer_time(): void
    {
        Http::fake();
        Http::get('https://api.example.com');

        $this->assertNull($this->events[1]->response->transferStats?->getTransferTime());
    }

    /**
     * A host that sends its headers and then stops. Laravel handles Guzzle 8's
     * ResponseTimeoutException without firing an event, so the SDK can't
     * count it. If this fails, Laravel now does: update the docs.
     */
    public function test_a_stall_halfway_through_the_body_has_no_end_event_with_guzzle_8(): void
    {
        try {
            Http::timeout(0.2)->get(self::$server->url . '/stall/400');
        } catch (\Throwable) {
        }
        $guzzle8 = class_exists(\GuzzleHttp\Exception\ResponseTimeoutException::class);

        $this->assertSame($guzzle8 ? ['RequestSending'] : ['RequestSending', 'ConnectionFailed'], $this->names());
    }
}
