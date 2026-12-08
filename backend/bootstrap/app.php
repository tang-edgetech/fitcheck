<?php

use App\Http\Middleware\AuditMutations;
use App\Http\Middleware\EnforceSessionPolicy;
use App\Http\Middleware\EnsureOnboarded;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SkipAudit;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Support\Audit;
use App\Support\Monitor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Session cookies + CSRF for the Next.js app (same-site SPA auth)
        $middleware->statefulApi();
        // The tester's analytics beacon carries no cookies and changes nothing a visitor owns
        $middleware->validateCsrfTokens(except: ['api/public/collect']);
        // Same CSRF check, but the XSRF-TOKEN cookie may live on another domain than the sign-in cookie
        $middleware->replace(Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, PreventRequestForgery::class);
        // The Next.js server proxies /api and /sanctum; trust its forwarded headers (TRUSTED_PROXIES in .env)
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'audit' => AuditMutations::class,
            'audit.skip' => SkipAudit::class,
            'onboarded' => EnsureOnboarded::class,
            'session.policy' => EnforceSessionPolicy::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Permission denials are security events. Write/delete requests are already audited by the
        // AuditMutations middleware, so record the read-only ones here (one row per denial).
        $exceptions->report(function (AuthorizationException|AccessDeniedHttpException $e) {
            if (in_array(request()->method(), ['GET', 'HEAD'], true)) {
                Audit::failed('access.denied', [], ['reason' => $e->getMessage(), 'route' => request()->route()?->getName()], null, 403);
            }
        })->stop();

        // Abnormal requests go to the system log, tagged "[security]" (Monitor groups repeats).
        // Returning nothing keeps Laravel's normal response.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            Monitor::flag('security', 'rate_limited', 'Too many requests to '.($request->route()?->getName() ?? '/'.$request->path()), ['path' => '/'.$request->path(), 'retry_after' => $e->getHeaders()['Retry-After'] ?? null]);
        });
        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            Monitor::flag('security', 'csrf_failed', 'Request refused: missing or expired CSRF token (old tab, or a request from another site)', ['path' => '/'.$request->path()], 'notice');
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            // Scanners looking for config files, backups or admin panels of other software
            if (preg_match('#(^|/)(\.env|\.git|\.svn|\.ht|wp-|wordpress|phpmyadmin|pma|xmlrpc|vendor/|storage/|config\.|backup|\.sql|\.bak|\.zip|etc/passwd|cgi-bin|shell|eval)|\.php$|\.\./#i', $request->path())) {
                Monitor::flag('security', 'probe', 'Scan for a sensitive file: /'.$request->path(), ['path' => '/'.$request->path()]);
            }
        });
    })->create();
