<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as Base;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * CSRF protection, with the XSRF-TOKEN cookie allowed on a different domain than the sign-in cookie.
 *
 * The site (fitcheck.smartsitecp.com) must read XSRF-TOKEN to send it back, so that cookie goes on the parent
 * domain (XSRF_COOKIE_DOMAIN=.smartsitecp.com). The sign-in cookie doesn't need to be read by anyone, so it can
 * stay on the API's own address (SESSION_DOMAIN empty) and never reaches the other *.smartsitecp.com sites.
 * A sibling site can't use the token on its own: it must match the token inside the (host-only) session.
 */
class PreventRequestForgery extends Base
{
    protected function newCookie($request, $config)
    {
        $cookie = parent::newCookie($request, $config);
        $domain = config('session.xsrf_domain');

        return $domain ? $cookie->withDomain($domain) : $cookie;
    }
}
