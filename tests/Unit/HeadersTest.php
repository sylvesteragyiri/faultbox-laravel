<?php

namespace Faultbox\Laravel\Tests\Unit;

use Faultbox\Laravel\Support\Headers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HeadersTest extends TestCase
{
    /** @param array<string, string> $want */
    #[DataProvider('usable')]
    public function test_reads_headers(mixed $config, array $want): void
    {
        $this->assertSame(['headers' => $want, 'problems' => []], Headers::parse($config));
    }

    public static function usable(): array
    {
        $access = ['CF-Access-Client-Id' => 'abc.access', 'CF-Access-Client-Secret' => 'xyz'];

        return [
            'unset' => [null, []],
            'empty' => ['', []],
            'not headers at all' => [true, []],
            'env string' => ['CF-Access-Client-Id: abc.access, CF-Access-Client-Secret: xyz', $access],
            'no spaces, trailing comma' => ['CF-Access-Client-Id:abc.access,CF-Access-Client-Secret:xyz,', $access],
            'one per line' => ["CF-Access-Client-Id: abc.access\r\nCF-Access-Client-Secret: xyz\n", $access],
            'comma and line break' => ["CF-Access-Client-Id: abc.access,\n  CF-Access-Client-Secret: xyz", $access],
            'config array' => [$access, $access],
            'config list' => [['CF-Access-Client-Id: abc.access', 'CF-Access-Client-Secret: xyz'], $access],
            'commas, URLs and times in values' => [
                'X-Tags: a, b, X-Urls: http://a.test, https://b.test:8443/x, X-Date: Mon, 10:30',
                ['X-Tags' => 'a, b', 'X-Urls' => 'http://a.test, https://b.test:8443/x', 'X-Date' => 'Mon, 10:30'],
            ],
            'number' => [['X-Tenant' => 42], ['X-Tenant' => '42']],
            'the last one wins, in any case' => ['X-Team: a, x-team: b', ['x-team' => 'b']],
        ];
    }

    #[DataProvider('unusable')]
    public function test_leaves_out_unusable_headers_and_says_why(mixed $config, string $problem): void
    {
        $parsed = Headers::parse($config);

        $this->assertSame([], $parsed['headers']);
        $this->assertCount(1, $parsed['problems']);
        $this->assertStringContainsString($problem, $parsed['problems'][0]);
        $this->assertStringNotContainsString('hunter2', $parsed['problems'][0], 'values may be secrets');
    }

    public static function unusable(): array
    {
        return [
            'a value on its own' => ['hunter2', "Header 1 isn't written as"],
            'a space in the name' => [['X Team' => 'hunter2'], "Header 1 isn't written as"],
            'a line break in the name' => [["X-Team\n" . 'X' => 'hunter2'], "Header 1 isn't written as"],
            'no value' => ['X-Team:', 'X-Team has no value'],
            'an unset env variable' => [['X-Team' => null], 'X-Team has no value'],
            'an array as the value' => [['X-Team' => ['hunter2']], 'X-Team has no value'],
            'a second header smuggled in' => [['X-Team' => "hunter2\r\nX-Admin: 1"], 'X-Team has a line break'],
            'set by the package' => ['content-encoding: hunter2', "content-encoding can't be changed"],
            'the API key' => ['X-Faultbox-Key: hunter2', "X-Faultbox-Key can't be changed"],
        ];
    }

    public function test_one_bad_header_does_not_lose_the_others(): void
    {
        $parsed = Headers::parse(['X-Team' => 'shop', 'X-Empty' => '']);

        $this->assertSame(['X-Team' => 'shop'], $parsed['headers']);
        $this->assertSame(['X-Empty has no value.'], $parsed['problems']);
    }
}
