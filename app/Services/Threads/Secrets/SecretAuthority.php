<?php

namespace App\Services\Threads\Secrets;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The public certificate of the broker's proxy, which a sandbox must trust before the proxy can put a key in a request.
 * Only jobs ask for it. Null when the broker does not answer or is of a version that cannot hide keys.
 */
class SecretAuthority
{
    private const string CACHE_KEY = 'thread-secrets:authority';

    public function certificate(): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_string($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->get(rtrim((string) config('yak.threads.auth_proxy_url'), '/') . '/yak-secrets/ca.pem');
        } catch (Throwable) {
            return null;
        }

        $certificate = $response->ok() ? trim($response->body()) : '';

        if (! str_starts_with($certificate, '-----BEGIN CERTIFICATE-----') || openssl_x509_parse($certificate) === false) {
            return null;
        }

        Cache::put(self::CACHE_KEY, $certificate, now()->addMinutes(10));

        return $certificate;
    }
}
