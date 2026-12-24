<?php

namespace Faultbox\Laravel\Tests\Feature;

use Faultbox\Laravel\Client;
use Faultbox\Laravel\OutgoingMonitor;
use Faultbox\Laravel\Support\OutgoingPool;
use Faultbox\Laravel\Tests\Fixtures\LocalHttpServer;
use Faultbox\Laravel\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class OutgoingMonitorTest extends TestCase
{
    /** 2026-12-14T10:17:20Z, inside the period that starts at 10:15. */
    private const NOW = 1_797_243_440.0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('faultbox.outgoing.enabled', true);
        $app['config']->set('faultbox.outgoing.interval', 0); // send with every flush, except in the pooling tests
    }

    private function client(): Client
    {
        return $this->app->make(Client::class);
    }

    /** @return array<string, int> the outcomes that happened, with their counts */
    private static function outcomes(array $total): array
    {
        return array_filter(array_intersect_key($total, array_flip(OutgoingMonitor::OUTCOMES)));
    }

    private static function calls(array $total): int
    {
        return array_sum(self::outcomes($total));
    }

    public function test_calls_are_totalled_per_host_with_their_outcome(): void
    {
        $fake = $this->fake();
        $this->client()->setClock(fn (): float => self::NOW);
        Http::fake([
            'api.example.com/missing' => Http::response('', 404),
            'api.example.com/limited' => Http::response('', 429),
            'api.example.com/broken' => Http::response('', 503),
            'api.example.com/down' => Http::failedConnection(),
            '*' => Http::response('ok'),
        ]);
        foreach (['ok', 'ok', 'missing', 'limited', 'broken', 'down'] as $path) {
            rescue(fn () => Http::get("https://API.example.com/$path"), report: false);
        }
        Http::get('https://maps.example.com:8443/geocode');
        $this->assertSame([], $fake->telemetryBatches(), 'nothing is sent before the flush');
        $this->client()->flush();

        $this->assertCount(1, $fake->telemetryBatches(), 'one request per flush');
        [$api, $maps] = $fake->outgoing();
        $this->assertSame('api.example.com', $api['host']);
        $this->assertSame('2026-12-14T10:15:00.000Z', $api['timestamp'], 'the start of the 5-minute period');
        $this->assertSame(['ok' => 2, 'client_error' => 1, 'rate_limited' => 1, 'server_error' => 1, 'connection_failed' => 1], self::outcomes($api));
        $this->assertCount(14, $api['buckets']);
        $this->assertSame(6, array_sum($api['buckets']), 'every call is in one bucket');
        $this->assertSame('maps.example.com:8443', $maps['host']);

        $samples = $fake->outgoingSamples();
        $this->assertSame(['server_error', 'connection_failed'], array_column($samples, 'outcome'), 'only failed calls; a 404 or 429 is counted, not kept');
        $this->assertSame(['GET', '/broken', 503], [$samples[0]['method'], $samples[0]['path'], $samples[0]['status']]);
        $this->assertArrayNotHasKey('status', $samples[1]);

        $this->client()->flush();
        $this->assertCount(1, $fake->telemetryBatches(), 'totals reset after a flush');
    }

    public function test_real_timeouts_refusals_and_slow_calls(): void
    {
        $this->app['config']->set('faultbox.outgoing.slow_ms', 40);
        $fake = $this->refreshClient()->fake();
        $server = new LocalHttpServer();
        $closed = LocalHttpServer::closedHost();
        try {
            Http::pool(fn (Pool $pool) => [
                $pool->get($server->url . '/slow/60'),
                $pool->get("http://$closed/"),
            ]);
            Http::get($server->url . '/redirect/1');
            rescue(fn () => Http::timeout(0.2)->get($server->url . '/slow/400'), report: false);
        } finally {
            $server->stop();
        }
        $this->client()->flush();

        $byHost = [];
        foreach ($fake->outgoing() as $total) { // two periods if the clock passes one meanwhile
            foreach (self::outcomes($total) as $outcome => $n) {
                $byHost[$total['host']][$outcome] = ($byHost[$total['host']][$outcome] ?? 0) + $n;
            }
        }
        $this->assertSame(['ok' => 2, 'timed_out' => 1], $byHost[$server->host], 'a redirect is one call');
        $this->assertSame(['connection_failed' => 1], $byHost[$closed]);

        $slow = array_values(array_filter($fake->outgoingSamples(), fn ($s) => $s['outcome'] === 'ok'));
        $this->assertSame('/slow/*', $slow[0]['path']);
        $this->assertGreaterThanOrEqual(40, $slow[0]['duration_ms']);
        $timeout = array_values(array_filter($fake->outgoingSamples(), fn ($s) => $s['outcome'] === 'timed_out'));
        $this->assertGreaterThanOrEqual(150, $timeout[0]['duration_ms'], 'a failed call has its duration too');
    }

    public function test_every_retry_counts(): void
    {
        $fake = $this->fake();
        Http::fake(['*' => Http::response('', 500)]);
        rescue(fn () => Http::retry(3, 0)->get('https://api.example.com'), report: false);
        $this->client()->flush();

        $this->assertSame(3, array_sum(array_column($fake->outgoing(), 'server_error')));
    }

    public function test_secrets_in_urls_never_leave_the_app(): void
    {
        $fake = $this->fake();
        Http::fake(['*' => Http::failedConnection('cURL error 7 for https://user:hunter2@hooks.example.com/?key=s3cret')]);
        foreach ([
            'https://user:hunter2@hooks.example.com/services/T024BE7LD/B01ABCDEF/abcdefghijklmnopqrstuvwx?key=s3cret#frag',
            'https://hooks.example.com/bot123456:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw/sendMessage',
            'https://hooks.example.com/users/jane.doe%40example.com/QwErTyUiOpAsDfGhJk',
        ] as $url) {
            rescue(fn () => Http::withToken('s3cret')->post($url, ['card' => '4242424242424242']), report: false);
        }
        $this->client()->flush();

        $this->assertSame(['/services/*/*/*', '/*/sendMessage', '/users/*/*'], array_column($fake->outgoingSamples(), 'path'));
        $json = (string) json_encode($fake->telemetryBatches());
        foreach (['hunter2', 's3cret', 'frag', 'T024BE7LD', 'abcdefgh', '123456', 'AAHdq', 'jane', 'QwErTy', '4242424242424242', 'cURL'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    #[DataProvider('paths')]
    public function test_paths_are_reduced_to_patterns(string $path, string $pattern): void
    {
        $this->assertSame($pattern, OutgoingMonitor::pathPattern($path));
    }

    public static function paths(): array
    {
        return [
            'empty' => ['', '/'],
            'root' => ['/', '/'],
            'words stay' => ['/v1/payment_intents/search', '/v1/payment_intents/search'],
            'versions stay' => ['/api/v2.1/orders', '/api/v2.1/orders'],
            'prefixed id' => ['/v1/customers/cus_9s6XKzkNRiz8i3/sources', '/v1/customers/*/sources'],
            'file and account' => ['/2010-04-01/Accounts/AC5ef8732a3c49700934481addd5ce1659/Messages.json', '/*/Accounts/*/Messages.json'],
            'camel case method' => ['/getUpdates', '/getUpdates'],
            'encoded email' => ['/u/jane%40example.com', '/u/*'],
            'encoded slash and spaces' => ['/files/my%20report%2Fq', '/files/*'],
            'all-letter token' => ['/hook/abcdefghijklmnopqrstuvwx', '/hook/*'],
            'mixed-case token' => ['/hook/aBcDeFgHiJkLmNoP', '/hook/*'],
            'trailing newline' => ["/orders/open\n", '/orders/*'],
            'trailing slash' => ['/orders/', '/orders/'],
            'long' => [str_repeat('/segment', 40), str_repeat('/segment', 24) . '/*'],
        ];
    }

    public function test_hosts_can_be_grouped_and_ignored(): void
    {
        $this->app['config']->set('faultbox.outgoing.group', ['*.myshopify.com']);
        $this->app['config']->set('faultbox.outgoing.ignore', ['localhost', '*.internal']);
        $fake = $this->refreshClient()->fake();
        Http::fake(['*' => Http::response('', 500)]);
        foreach (['acme.myshopify.com', 'globex.myshopify.com', 'localhost:9200', 'search.internal', 'bücher.example'] as $host) {
            Http::get("https://$host/orders");
        }
        $this->client()->flush();

        $this->assertSame(['*.myshopify.com', OutgoingMonitor::OTHER], array_column($fake->outgoing(), 'host'));
        $this->assertSame(2, $fake->outgoing()[0]['server_error']);
        $this->assertStringNotContainsString('acme', (string) json_encode($fake->telemetryBatches()), 'samples are grouped too');
    }

    public function test_past_the_cap_hosts_are_counted_as_other(): void
    {
        $fake = $this->fake();
        $this->client()->setClock(fn (): float => self::NOW);
        Http::fake(['*' => Http::response('', 500)]);
        for ($i = 0; $i < 210; $i++) {
            Http::get("https://shop{$i}.example.com/");
        }
        $this->client()->flush();

        $totals = $fake->outgoing();
        $this->assertCount(201, $totals);
        $this->assertSame([OutgoingMonitor::OTHER, 10], [$totals[200]['host'], $totals[200]['server_error']]);
        $this->assertCount(50, $fake->outgoingSamples(), 'samples are capped, calls are still counted');
    }

    public function test_one_host_keeps_only_a_few_samples(): void
    {
        $fake = $this->fake();
        Http::fake(['*' => Http::response('', 500)]);
        for ($i = 0; $i < 8; $i++) {
            Http::get('https://api.example.com/');
        }
        $this->client()->flush();

        $this->assertCount(5, $fake->outgoingSamples());
        $this->assertSame(8, array_sum(array_map(self::calls(...), $fake->outgoing())));
    }

    public function test_samples_carry_the_requests_correlation_id(): void
    {
        $fake = $this->fake();
        Http::fake(['*' => Http::response('', 500)]);
        Route::get('/checkout', fn () => Http::get('https://api.example.com')->status());
        $this->get('/checkout', ['X-Request-Id' => 'req-42']);
        $this->client()->flush();

        $this->assertSame('req-42', $fake->outgoingSamples()[0]['correlation_id']);
    }

    /**
     * One PHP-FPM request per step, each with a fresh client, as in
     * production: what each one sent.
     *
     * @param  list<array{float, int}>  $steps  seconds since NOW, and the status the host answers
     * @return list<list<array>> totals sent per step
     */
    private function requests(string $path, array $steps): array
    {
        $this->app['config']->set('faultbox.outgoing.interval', 60);
        $this->app['config']->set('faultbox.outgoing.pool_path', $path);
        $sent = [];
        Http::fake(['*' => fn ($request) => Http::response('', (int) basename($request->url()))]);
        foreach ($steps as [$at, $status]) {
            $client = $this->refreshClient();
            $client->setClock(static fn (): float => self::NOW + $at);
            $fake = $client->fake();
            Http::get("https://api.example.com/$status");
            $client->flush();
            $sent[] = $fake->outgoing();
        }

        return $sent;
    }

    private function poolPath(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fbx-pool-');
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return $path;
    }

    public function test_totals_are_pooled_across_processes_and_sent_once_a_minute(): void
    {
        $sent = $this->requests($this->poolPath(), [[0, 200], [30, 200], [59, 404], [61, 200]]);

        $this->assertSame([[], [], []], array_slice($sent, 0, 3), 'still inside the minute: no request at all');
        $this->assertCount(1, $sent[3]);
        $this->assertSame(['ok' => 3, 'client_error' => 1], self::outcomes($sent[3][0]));
    }

    public function test_a_failure_is_sent_sooner_but_not_with_every_request(): void
    {
        $sent = $this->requests($this->poolPath(), [[0, 200], [5, 500], [11, 500], [12, 500], [20, 500], [22, 500]]);

        $this->assertSame([0, 0, 1, 0, 0, 1], array_map('count', $sent));
        $this->assertSame(['ok' => 1, 'server_error' => 2], self::outcomes($sent[2][0]));
        $this->assertSame(['server_error' => 3], self::outcomes($sent[5][0]));
        $this->assertLessThan(60, OutgoingPool::URGENT);
    }

    public function test_totals_sent_late_keep_their_period_and_old_ones_are_dropped(): void
    {
        $sent = $this->requests($this->poolPath(), [[0, 200], [3_600, 200]]);
        $this->assertSame(['2026-12-14T10:15:00.000Z', '2026-12-14T11:15:00.000Z'], array_column($sent[1], 'timestamp'));

        // The server would reject the whole batch for one total over 24 hours old.
        $sent = $this->requests($this->poolPath(), [[0, 200], [90_000, 200]]);
        $this->assertCount(1, $sent[1]);
        $this->assertSame('2026-12-15T11:15:00.000Z', $sent[1][0]['timestamp']);
    }

    public function test_a_pool_that_cannot_be_used_drops_totals_instead_of_sending_each_request(): void
    {
        $this->assertSame([[]], $this->requests(sys_get_temp_dir() . '/faultbox-missing-dir/pool.json', [[0, 500]]));
        $this->assertSame(1, $this->client()->stats()['dropped_outgoing']);
    }

    public function test_a_damaged_pool_file_is_replaced(): void
    {
        $path = $this->poolPath();
        file_put_contents($path, '{"since": "soon", "totals": 7');
        $sent = $this->requests($path, [[0, 200], [61, 200]]);

        $this->assertSame(2, self::calls($sent[1][0]));
    }

    public function test_a_faultbox_outage_never_breaks_the_apps_call(): void
    {
        $this->client()->fake(fn () => throw new \RuntimeException('Faultbox is down'));
        Http::fake(['*' => Http::sequence()->push('fine')->pushFailedConnection()]);

        $this->assertSame('fine', Http::get('https://api.example.com')->body());
        $this->client()->flush();
        $this->expectException(ConnectionException::class);
        Http::get('https://api.example.com');
    }

    public function test_outgoing_monitoring_can_be_turned_off(): void
    {
        $this->app['config']->set('faultbox.outgoing.enabled', false);
        $client = $this->refreshClient();
        $fake = $client->fake();
        Http::fake();
        Http::get('https://api.example.com');
        $client->flush();

        $this->assertNull($client->outgoing());
        $this->assertSame([], $fake->telemetryBatches());
    }
}
