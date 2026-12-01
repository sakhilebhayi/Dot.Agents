<?php

namespace Tests\Unit\Services\Http;

use App\Services\Http\SafeHttp;
use App\Services\Http\UnsafeUrl;
use App\Services\Http\UrlGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SafeHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => ['93.184.216.34']));
    }

    public function test_an_oversized_body_without_a_content_length_is_refused(): void
    {
        // A chunked answer: no Content-Length header, so only the read itself can tell.
        Http::fake(['api.example.com/*' => Http::response(str_repeat('x', SafeHttp::MAX_BYTES + 1), 200, ['Transfer-Encoding' => 'chunked'])]);

        $this->expectException(UnsafeUrl::class);

        app(SafeHttp::class)->send('GET', 'https://api.example.com/big', [], null, 5);
    }

    public function test_a_body_within_the_cap_is_returned(): void
    {
        Http::fake(['api.example.com/*' => Http::response(str_repeat('x', 1000), 200)]);

        $this->assertSame(1000, strlen(app(SafeHttp::class)->send('POST', 'https://api.example.com/ok', [], ['a' => 1], 5)->body()));
    }

    public function test_the_pinned_address_uses_curls_bracketed_form_for_ipv6(): void
    {
        $this->assertSame('api.example.com:443:93.184.216.34', SafeHttp::resolveEntry('api.example.com', 443, '93.184.216.34'));
        $this->assertSame('api.example.com:443:[2606:2800:220:1::1]', SafeHttp::resolveEntry('api.example.com', 443, '2606:2800:220:1::1'));
    }
}
