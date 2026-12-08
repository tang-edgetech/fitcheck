<?php

namespace App\Support;

/**
 * Reads device type, browser and operating system from a User-Agent string.
 * Small on purpose (no package): good enough for analytics, not for feature detection.
 */
class UserAgent
{
    private const BOTS = '/bot\b|bot\/|crawl|spider|slurp|mediapartners|facebookexternalhit|embedly|quora link|whatsapp|telegrambot|discordbot|preview|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl\/|wget\/|python-|go-http|java\/|okhttp|axios|node-fetch|phantomjs|puppeteer|playwright|selenium/i';

    /** @return array{device_type: string, browser: ?string, browser_version: ?string, os: ?string, os_version: ?string, is_bot: bool} */
    public static function parse(?string $ua): array
    {
        $ua = (string) $ua;
        $bot = $ua === '' || (bool) preg_match(self::BOTS, $ua);
        [$os, $osVer] = self::os($ua);
        [$browser, $ver] = self::browser($ua);

        return [
            'device_type' => $bot ? 'bot' : self::device($ua, $os),
            'browser' => $browser,
            'browser_version' => $ver,
            'os' => $os,
            'os_version' => $osVer,
            'is_bot' => $bot,
        ];
    }

    private static function device(string $ua, ?string $os): string
    {
        if (preg_match('/smart-?tv|smarttv|googletv|appletv|hbbtv|netcast|webos.*tv|tizen.*tv|bravia|roku|aftb|aftt|aftm|crkey|\btv\b/i', $ua)) {
            return 'tv';
        }
        if (preg_match('/ipad|tablet|playbook|silk|kindle|(android(?!.*mobile))/i', $ua)) {
            return 'tablet';
        }
        if (preg_match('/mobi|iphone|ipod|android|blackberry|opera mini|iemobile|windows phone/i', $ua)) {
            return 'mobile';
        }

        return 'desktop';
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function os(string $ua): array
    {
        $rules = [
            ['/windows phone(?: os)? ([\d.]+)/i', 'Windows Phone'],
            ['/windows nt 10\.0/i', 'Windows', '10/11'],
            ['/windows nt 6\.3/i', 'Windows', '8.1'],
            ['/windows nt 6\.2/i', 'Windows', '8'],
            ['/windows nt 6\.1/i', 'Windows', '7'],
            ['/windows/i', 'Windows'],
            ['/(?:iphone|ipad|ipod).*? os ([\d_]+)/i', 'iOS'],
            ['/android ([\d.]+)/i', 'Android'],
            ['/android/i', 'Android'],
            ['/cros [\w]+ ([\d.]+)/i', 'ChromeOS'],
            ['/mac os x ([\d_.]+)/i', 'macOS'],
            ['/macintosh/i', 'macOS'],
            ['/harmonyos/i', 'HarmonyOS'],
            ['/tizen ?([\d.]*)/i', 'Tizen'],
            ['/web0s|webos/i', 'webOS'],
            ['/linux/i', 'Linux'],
        ];
        foreach ($rules as $r) {
            if (preg_match($r[0], $ua, $m)) {
                $ver = $r[2] ?? (isset($m[1]) && $m[1] !== '' ? str_replace('_', '.', $m[1]) : null);

                return [$r[1], $ver ? self::major($ver, $r[1] === 'macOS' || $r[1] === 'iOS' ? 2 : 1) : null];
            }
        }

        return [null, null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function browser(string $ua): array
    {
        // Order matters: many browsers also say "Chrome" and "Safari"
        $rules = [
            ['/edg(?:e|a|ios)?\/([\d.]+)/i', 'Edge'],
            ['/opr\/([\d.]+)|opera.*version\/([\d.]+)/i', 'Opera'],
            ['/samsungbrowser\/([\d.]+)/i', 'Samsung Internet'],
            ['/ucbrowser\/([\d.]+)/i', 'UC Browser'],
            ['/yabrowser\/([\d.]+)/i', 'Yandex'],
            ['/huaweibrowser\/([\d.]+)/i', 'Huawei Browser'],
            ['/miuibrowser\/([\d.]+)/i', 'Mi Browser'],
            ['/vivobrowser\/([\d.]+)/i', 'Vivo Browser'],
            ['/heytapbrowser\/([\d.]+)/i', 'HeyTap Browser'],
            ['/fban|fbav|fb_iab/i', 'Facebook app'],
            ['/instagram/i', 'Instagram app'],
            ['/line\/([\d.]+)/i', 'LINE app'],
            ['/crios\/([\d.]+)/i', 'Chrome'],
            ['/fxios\/([\d.]+)/i', 'Firefox'],
            ['/firefox\/([\d.]+)/i', 'Firefox'],
            ['/chrome\/([\d.]+)/i', 'Chrome'],
            ['/version\/([\d.]+).*safari/i', 'Safari'],
            ['/safari/i', 'Safari'],
            ['/msie ([\d.]+)|trident.*rv:([\d.]+)/i', 'Internet Explorer'],
        ];
        foreach ($rules as [$re, $name]) {
            if (preg_match($re, $ua, $m)) {
                $ver = $m[1] ?? '';
                if ($ver === '' && isset($m[2])) {
                    $ver = $m[2];
                }

                return [$name, $ver !== '' ? self::major($ver, 1) : null];
            }
        }

        return [null, null];
    }

    /** "17.4.1" → "17" (parts = 1) or "17.4" (parts = 2) */
    private static function major(string $v, int $parts): string
    {
        return substr(implode('.', array_slice(explode('.', $v), 0, $parts)), 0, 20);
    }
}
