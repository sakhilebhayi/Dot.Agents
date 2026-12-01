<?php

namespace App\Services\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The only way the platform calls a URL it was given: guarded by UrlGuard, with a timeout, redirects never followed
 * unseen (a public URL could otherwise bounce us to an internal one), and the connection pinned to the address UrlGuard
 * approved.
 *
 * The size cap does not trust Content-Length: a chunked answer carries none. curl aborts the transfer once more than
 * MAX_BYTES have arrived, and the body is measured again after the read as a hard backstop.
 */
class SafeHttp
{
    public const MAX_BYTES = 2_000_000;

    public function __construct(private readonly UrlGuard $guard) {}

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     *
     * @throws UnsafeUrl
     * @throws ConnectionException
     */
    public function send(string $method, string $url, array $headers, ?array $json, int $timeout): Response
    {
        $target = $this->guard->assertSafe($url);
        $tooLarge = false;

        $options = ['on_headers' => function ($response) {
            if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                throw new UnsafeUrl('The response is too large.');
            }
        }, 'curl' => []];

        if (defined('CURLOPT_XFERINFOFUNCTION')) {
            $options['curl'][CURLOPT_NOPROGRESS] = false;
            $options['curl'][CURLOPT_XFERINFOFUNCTION] = function ($handle, int $total, int $received) use (&$tooLarge): int {
                return ($tooLarge = $received > self::MAX_BYTES) ? 1 : 0;
            };
        }

        if (! filter_var($target['host'], FILTER_VALIDATE_IP) && defined('CURLOPT_RESOLVE')) {
            $options['curl'][CURLOPT_RESOLVE] = [self::resolveEntry($target['host'], $target['port'], $target['ip'])];
        }

        $request = Http::timeout($timeout)->connectTimeout(min($timeout, 5))->withoutRedirecting()->withOptions($options)->withHeaders($headers);

        try {
            $response = $json === null ? $request->send($method, $url) : $request->send($method, $url, ['json' => $json]);
        } catch (Throwable $e) {
            throw $tooLarge ? new UnsafeUrl('The response is too large.') : $e;
        }

        if (strlen($response->body()) > self::MAX_BYTES) {
            throw new UnsafeUrl('The response is too large.');
        }

        return $response;
    }

    /** curl's CURLOPT_RESOLVE form is host:port:address, with an IPv6 address in brackets. */
    public static function resolveEntry(string $host, int $port, string $ip): string
    {
        $address = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$ip}]" : $ip;

        return "{$host}:{$port}:{$address}";
    }
}
