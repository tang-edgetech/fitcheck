<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Writes abnormal activity to the system log (Admin › System log) with enough detail to trace it:
 * the event name, the visitor's IP, country, browser, Cloudflare ray id, origin and path.
 *
 * Messages start with a tag, e.g. "[security]" or "[collect]", so the log can be searched by it.
 * The same event from the same source is written once per 10 minutes; the next entry says how many
 * were skipped in between, so a flood can't fill the log.
 * Requests from this computer or the local network (localhost testing) are written as "info" and
 * marked "local", because they're expected to have no country and odd data.
 */
class Monitor
{
    private const WINDOW = 600;

    /**
     * @param  string  $tag  security | collect | device-view | …
     * @param  string  $event  short machine name, e.g. rate_limited
     * @param  string|null  $key  what counts as "the same source" (default: the visitor's IP)
     */
    public static function flag(string $tag, string $event, string $message, array $context = [], string $level = 'warning', ?string $key = null): void
    {
        try {
            $request = app()->bound('request') ? request() : null;
            $ip = $request ? ClientIp::of($request) : null;
            $local = $request && static::isLocal($request);

            $cacheKey = 'monitor:'.$tag.':'.$event.':'.sha1($key ?? (string) $ip);
            if (! Cache::add($cacheKey, 1, self::WINDOW)) {
                Cache::add($cacheKey.':skipped', 0, self::WINDOW * 6);
                Cache::increment($cacheKey.':skipped');

                return;
            }
            $skipped = (int) Cache::pull($cacheKey.':skipped', 0);

            $context = ['event' => $tag.'.'.$event] + Audit::clean($context) + array_filter([
                'client_ip' => $ip,
                'country' => $request?->header('CF-IPCountry'),
                'cf_ray' => $request?->header('CF-Ray'),
                'via_cloudflare' => $request ? ClientIp::viaCloudflare($request) : null,
                'remote_addr' => $request?->server('REMOTE_ADDR'),
                'cf_connecting_ip' => $request?->header('CF-Connecting-IP'),
                'method' => $request?->method(),
                'route' => $request?->route()?->getName(),
                'origin' => $request?->header('Origin'),
                'referer' => $request ? Str::limit((string) $request->header('Referer'), 250, '') : null,
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 300, '') : null,
                'user' => $request?->user()?->username,
                'local' => $local ?: null,
                'repeats_skipped' => $skipped ?: null,
            ], fn ($v) => $v !== null && $v !== '');

            Log::log($local ? 'info' : $level, '['.$tag.'] '.$message.($local ? ' (local test)' : ''), $context);
        } catch (Throwable) {
            // Monitoring must never break the request
        }
    }

    /** From this computer or a private network: a developer testing, not a real visitor */
    public static function isLocal(Request $request): bool
    {
        $ip = (string) ClientIp::of($request);

        return app()->environment('local') || $ip === '' || IpUtils::isPrivateIp($ip);
    }
}
