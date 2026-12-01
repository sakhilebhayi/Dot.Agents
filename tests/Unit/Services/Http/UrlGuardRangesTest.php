<?php

namespace Tests\Unit\Services\Http;

use App\Services\Http\UrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** N-05: addresses that carry or translate to IPv4, and the old site-local range, are never treated as public. */
class UrlGuardRangesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function notPublic(): array
    {
        return [
            'NAT64 to metadata' => ['64:ff9b::a9fe:a9fe'],
            'NAT64 to loopback' => ['64:ff9b::7f00:1'],
            'local NAT64' => ['64:ff9b:1::1'],
            '6to4 of a private address' => ['2002:c0a8:0101::1'],
            '6to4 of a public address' => ['2002:0808:0808::1'],
            'site-local' => ['fec0::1'],
            'site-local, upper end' => ['feff::1'],
        ];
    }

    #[DataProvider('notPublic')]
    public function test_the_address_is_not_public(string $ip): void
    {
        $this->assertFalse(UrlGuard::isPublicIp($ip));
    }

    public function test_ordinary_public_addresses_still_pass(): void
    {
        $this->assertTrue(UrlGuard::isPublicIp('2606:4700:4700::1111'));
        $this->assertTrue(UrlGuard::isPublicIp('8.8.8.8'));
    }
}
