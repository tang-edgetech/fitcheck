<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The visitor's real IP address and Cloudflare location.
 * The site runs behind Cloudflare, so the connection comes from a Cloudflare server and the visitor's
 * address is in CF-Connecting-IP. That header is only believed when the request really came from
 * Cloudflare's published ranges; anyone else could make it up.
 */
class ClientIp
{
    /** https://www.cloudflare.com/ips/ */
    public const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function viaCloudflare(Request $request): bool
    {
        $peer = (string) $request->server('REMOTE_ADDR');

        return $peer !== '' && IpUtils::checkIp($peer, self::CLOUDFLARE);
    }

    public static function of(Request $request): ?string
    {
        $cf = trim((string) $request->header('CF-Connecting-IP'));
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) && self::viaCloudflare($request)) {
            return $cf;
        }

        return $request->ip();
    }

    /** @return array{country: ?string, region: ?string, city: ?string} from Cloudflare's headers ("Add visitor location headers" adds region and city) */
    public static function location(Request $request): array
    {
        if (! self::viaCloudflare($request)) {
            return ['country' => null, 'region' => null, 'city' => null];
        }
        $country = strtoupper(trim((string) $request->header('CF-IPCountry')));
        $clean = fn ($v) => ($v = trim(mb_substr((string) $v, 0, 100))) !== '' ? $v : null;

        return [
            // XX = unknown, T1 = Tor
            'country' => preg_match('/^[A-Z][A-Z0-9]$/', $country) && $country !== 'XX' ? $country : null,
            'region' => $clean($request->header('CF-Region')),
            'city' => $clean($request->header('CF-IPCity')),
        ];
    }
}
