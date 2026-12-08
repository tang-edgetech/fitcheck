<?php

namespace App\Http\Middleware;

use App\Support\ClientIp;
use Illuminate\Http\Middleware\TrustProxies;

/**
 * Whose X-Forwarded-* headers to believe:
 * - Cloudflare's servers (the live site runs behind Cloudflare), so the visitor's real IP and https are known.
 *   Without this every visitor looks like a Cloudflare server: sign-in lockouts and rate limits would hit
 *   strangers sharing that server, and the audit log couldn't tell anyone apart.
 * - TRUSTED_PROXIES in .env (via config, so it survives `php artisan config:cache`): locally 127.0.0.1, the
 *   Next.js dev server that proxies /api.
 * A forged X-Forwarded-For from a visitor is ignored: Laravel takes the last address no trusted proxy added.
 */
class TrustConfiguredProxies extends TrustProxies
{
    protected function proxies()
    {
        $list = array_values(array_filter(array_map('trim', explode(',', (string) config('fitcheck.trusted_proxies')))));

        return array_values(array_unique([...($list ?: ['127.0.0.1', '::1']), ...ClientIp::CLOUDFLARE]));
    }
}
