<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Visit;
use App\Support\ClientIp;
use App\Support\Monitor;
use App\Support\UserAgent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * POST /api/public/collect: the public tester reports a page view or a tester run.
 * The body is JSON sent as text/plain, so the browser sends it without a CORS preflight and without
 * cookies. No cookies are set: a visitor is recognised by a keyed hash of their IP and browser.
 * Anything rejected or incomplete is written to the system log, tagged "[collect]" (see Monitor).
 */
class CollectController extends Controller
{
    private const MAX_BODY = 4096;

    public function __invoke(Request $request): Response
    {
        $none = response()->noContent();
        $body = $request->getContent();
        // Only the tester's own pages may report (stops other sites from filling the stats)
        if (! $this->fromOurSite($request)) {
            Monitor::flag('collect', 'wrong_origin', "Beacon ignored: not sent from the tester's own pages", ['allowed' => config('cors.allowed_origins')]);

            return $none;
        }
        if (strlen($body) > self::MAX_BODY) {
            Monitor::flag('collect', 'too_large', 'Beacon ignored: body is larger than '.self::MAX_BODY.' bytes', ['bytes' => strlen($body)]);

            return $none;
        }
        $in = json_decode($body, true);
        if (! is_array($in)) {
            Monitor::flag('collect', 'bad_json', "Beacon ignored: body isn't JSON", ['body' => mb_substr($body, 0, 200), 'json_error' => json_last_error_msg()], 'notice');

            return $none;
        }
        $v = Validator::make($in, [
            'e' => ['required', 'in:pageview,test'],
            'sid' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,32}$/'],
            'h' => ['nullable', 'string', 'max:100'],
            'p' => ['nullable', 'string', 'max:2000'],
            'r' => ['nullable', 'string', 'max:2000'],
            's' => ['nullable', 'string', 'regex:/^\d{2,5}x\d{2,5}$/'],
            'v' => ['nullable', 'string', 'regex:/^\d{2,5}x\d{2,5}$/'],
            'l' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/'],
            't' => ['nullable', 'string', 'max:2048'],
            'g' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', 'in:scroll,grid'],
            'size' => ['nullable', 'in:true,fill'],
        ]);
        if ($v->fails()) {
            $bad = array_keys($v->errors()->toArray());
            Monitor::flag('collect', 'invalid', 'Beacon ignored: invalid '.implode(', ', $bad), [
                'errors' => $v->errors()->toArray(),
                'values' => array_intersect_key($in, array_flip($bad)),
            ], 'notice');

            return $none;
        }
        $d = $v->validated();
        $ua = mb_substr((string) $request->userAgent(), 0, 500);
        $ip = ClientIp::of($request);
        $path = (string) ($d['p'] ?? '/');
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $utm = fn ($k) => isset($query[$k]) && is_string($query[$k]) && $query[$k] !== '' ? mb_substr($query[$k], 0, 100) : null;
        $referrer = $this->webUrl($d['r'] ?? null);
        $refHost = $referrer ? strtolower((string) parse_url($referrer, PHP_URL_HOST)) : null;
        $site = strtolower((string) ($d['h'] ?? ''));
        $tested = $this->webUrl($d['t'] ?? null);
        $location = ClientIp::location($request);
        $agent = UserAgent::parse($ua);
        $this->checkQuality($request, $location, $agent, $ua);

        try {
            Visit::query()->create([
                'created_at' => now(),
                'event' => $d['e'],
                'site_host' => $site !== '' ? mb_substr($site, 0, 100) : null,
                'path' => mb_substr((string) (parse_url($path, PHP_URL_PATH) ?: '/'), 0, 300),
                // A link from the site's own pages isn't a referral
                'referrer' => $refHost && $refHost !== $site ? mb_substr($referrer, 0, 500) : null,
                'referrer_host' => $refHost && $refHost !== $site ? mb_substr(preg_replace('/^www\./', '', $refHost), 0, 190) : null,
                'utm_source' => $utm('utm_source'),
                'utm_medium' => $utm('utm_medium'),
                'utm_campaign' => $utm('utm_campaign'),
                'visitor_id' => substr(hash_hmac('sha256', $ip.'|'.$ua, (string) config('app.key')), 0, 16),
                'session_id' => $d['sid'],
                'ip' => $ip,
                ...$location,
                ...$agent,
                'screen' => $d['s'] ?? null,
                'viewport' => $d['v'] ?? null,
                'language' => isset($d['l']) ? strtolower($d['l']) : null,
                'tested_host' => $d['e'] === 'test' && $tested ? mb_substr(preg_replace('/^www\./', '', strtolower((string) parse_url($tested, PHP_URL_HOST))), 0, 190) : null,
                'tested_group' => $d['e'] === 'test' && isset($d['g']) ? mb_substr(strip_tags($d['g']), 0, 100) : null,
                'tested_view' => $d['e'] === 'test' ? ($d['view'] ?? null) : null,
                'tested_size' => $d['e'] === 'test' ? ($d['size'] ?? null) : null,
                'user_agent' => $ua !== '' ? $ua : null,
            ]);
            // Earlier visits from this address that arrived without a location get this one
            if ($location['country']) {
                Visit::query()->where('ip', $ip)->whereNull('country')->update($location);
            }
        } catch (Throwable $e) {
            Monitor::flag('collect', 'save_failed', "Beacon couldn't be saved: ".$e->getMessage(), ['exception' => get_class($e), 'event_type' => $d['e']], 'error', 'save');
        }

        return $none;
    }

    /** Note data that will show as "Unknown" in Analytics, so the cause can be found */
    private function checkQuality(Request $request, array $location, array $agent, string $ua): void
    {
        if (! ClientIp::viaCloudflare($request)) {
            Monitor::flag('collect', 'no_cloudflare', 'Visit reached the server without passing through Cloudflare: no country, and the IP may be a proxy');
        } elseif (! $location['country']) {
            Monitor::flag('collect', 'no_country', "Cloudflare sent no country for this visit (Tor, or an address it can't place)", [], 'info');
        } elseif (! $location['region'] && ! $location['city']) {
            Monitor::flag('collect', 'no_region', 'Cloudflare sent no region or city: turn on "Add visitor location headers" in Cloudflare (Rules > Managed Transforms)', [], 'notice', 'no_region');
        }
        if ($ua === '') {
            Monitor::flag('collect', 'no_user_agent', 'Visit with no browser name (user agent)', [], 'notice');
        } elseif (! $agent['is_bot'] && (! $agent['browser'] || ! $agent['os'])) {
            Monitor::flag('collect', 'unknown_agent', 'Browser or system not recognised: add a rule in app/Support/UserAgent.php', [
                'parsed' => array_intersect_key($agent, array_flip(['device_type', 'browser', 'os'])),
            ], 'info', $ua);
        }
    }

    private function fromOurSite(Request $request): bool
    {
        $from = $request->header('Origin') ?: $request->header('Referer');
        if (! $from) {
            return false;
        }
        $origin = strtolower((string) parse_url($from, PHP_URL_SCHEME)).'://'.strtolower((string) parse_url($from, PHP_URL_HOST))
            .(($port = parse_url($from, PHP_URL_PORT)) ? ':'.$port : '');
        $allowed = array_map(fn ($o) => strtolower(rtrim($o, '/')), (array) config('cors.allowed_origins'));

        return in_array($origin, $allowed, true);
    }

    /** An http(s) address, or null */
    private function webUrl(?string $u): ?string
    {
        $u = trim((string) $u);

        return $u !== '' && preg_match('#^https?://[^\s/]+#i', $u) && filter_var($u, FILTER_VALIDATE_URL) ? $u : null;
    }
}
