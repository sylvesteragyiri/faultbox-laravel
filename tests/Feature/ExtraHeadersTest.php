<?php

namespace Faultbox\Laravel\Tests\Feature;

use Faultbox\Laravel\Client;
use Faultbox\Laravel\Tests\Fixtures\LocalHttpServer;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\HttpTransport;
use Faultbox\Laravel\Transport\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/** FAULTBOX_HEADERS, checked against what a real server receives. */
class ExtraHeadersTest extends TestCase
{
    private static LocalHttpServer $server;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$server = new LocalHttpServer;
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        parent::tearDownAfterClass();
    }

    public function test_configured_headers_are_sent_with_every_delivery(): void
    {
        $received = $this->deliver('CF-Access-Client-Id: abc.access, CF-Access-Client-Secret: xyz');

        $this->assertSame('abc.access', $received['cf-access-client-id']);
        $this->assertSame('xyz', $received['cf-access-client-secret']);
        $this->assertSame('Bearer fbx_test', $received['authorization']);
        $this->assertSame('application/json', $received['content-type']);
        $this->assertArrayNotHasKey('x-faultbox-key', $received);
    }

    public function test_without_extra_headers_nothing_changes(): void
    {
        $received = $this->deliver(null);

        $this->assertSame('Bearer fbx_test', $received['authorization']);
        $this->assertSame(HttpTransport::USER_AGENT, $received['user-agent']);
        $this->assertArrayNotHasKey('x-faultbox-key', $received);
    }

    public function test_own_authorization_header_moves_the_api_key(): void
    {
        $received = $this->deliver(['authorization' => 'Basic dTpw', 'User-Agent' => 'shop']);

        $this->assertSame('Basic dTpw', $received['authorization']);
        $this->assertSame('fbx_test', $received['x-faultbox-key']);
        $this->assertSame('shop', $received['user-agent']);
    }

    public function test_streams_send_the_same_headers(): void
    {
        $transport = new HttpTransport(self::$server->url, 'fbx_test', 5.0, 5.0, ['Authorization' => 'Basic dTpw', 'X-Team' => 'shop']);
        $headers = (new \ReflectionMethod($transport, 'headers'))->invoke($transport);
        $response = (new \ReflectionMethod($transport, 'sendWithStreams'))
            ->invoke($transport, self::$server->url . '/headers', $headers, '{}');
        $received = json_decode($response->body, true);

        $this->assertSame('shop', $received['x-team']);
        $this->assertSame('Basic dTpw', $received['authorization']);
        $this->assertSame('fbx_test', $received['x-faultbox-key']);
    }

    public function test_the_test_command_names_an_unusable_header_and_still_sends(): void
    {
        $this->app['config']->set('faultbox.headers', ['CF-Access-Client-Id' => 'abc', 'CF-Access-Client-Secret' => null]);
        $this->refreshClient()->fake();

        $this->artisan('faultbox:test')
            ->expectsOutputToContain('CF-Access-Client-Secret has no value')
            ->assertSuccessful();
    }

    #[DataProvider('refusals')]
    public function test_the_test_command_tells_a_proxy_from_faultbox(Response $response, string $message): void
    {
        $this->app->make(Client::class)->fake(fn () => $response);

        $this->artisan('faultbox:test')->expectsOutputToContain($message)->assertFailed();
    }

    public static function refusals(): array
    {
        return [
            'redirect to a login' => [new Response(302), 'answered with a redirect (302)'],
            'proxy 401' => [new Response(401, '<html>'), 'in front of Faultbox refused the request (401)'],
            'proxy 403' => [new Response(403, '<html>'), 'in front of Faultbox refused the request (403)'],
            'Faultbox 403' => [new Response(403, '{"error":{"code":"project_disabled"}}'), 'The project is disabled'],
        ];
    }

    /** @return array<string, string> the headers the server received, names in lower case */
    private function deliver(mixed $headers): array
    {
        $this->app['config']->set([
            'faultbox.dsn' => self::$server->url,
            'faultbox.api_key' => 'fbx_test',
            'faultbox.timeout' => 5.0,
            'faultbox.connect_timeout' => 5.0,
            'faultbox.headers' => $headers,
        ]);
        $response = $this->refreshClient()->sendNow('/headers', ['event_id' => 'x']);
        $this->assertSame(200, $response->status, (string) $response->error);

        return json_decode($response->body, true);
    }
}
