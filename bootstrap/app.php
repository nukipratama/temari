<?php

use App\Console\Commands\ScheduleHeartbeatCommand;
use App\Http\Middleware\BlockDemoWrites;
use App\Http\Middleware\EnforceMaintenanceMode;
use App\Http\Middleware\EnsureDevtoolsAccess;
use App\Http\Middleware\EnsureOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MarkPushedInboxRowRead;
use App\Http\Middleware\SetDefaultNarrationOrigin;
use App\Http\Middleware\SetInertiaEtag;
use App\Http\Middleware\StampLastSeen;
use App\Support\NewExceptionLedger;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: static function (): void {
            Route::get('/ready', static fn () => response()->json(['status' => 'ready']));
            Route::get('/up/scheduler', static function () {
                try {
                    ScheduleHeartbeatCommand::freshAge();
                } catch (RuntimeException) {
                    return response()->json(['status' => 'failing'], Response::HTTP_SERVICE_UNAVAILABLE);
                }

                return response()->json(['status' => 'ok']);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Cloudflare Tunnel in prod: TLS terminates at the CF edge and
        // cloudflared (on the host) forwards plain HTTP to the container over the
        // docker bridge, so the immediate proxy the app sees is always a private
        // address. Trust only private ranges + loopback — enough to honor
        // X-Forwarded-Proto: https (otherwise Strava OAuth fails with redirect_uri
        // mismatch) without trusting a forwarded header spoofed from a public IP.
        // Laravel's default header set also trusts X-Forwarded-Host and
        // X-Forwarded-Prefix, which the CF edge relays from the client; narrowed
        // to the three this topology needs. Host keeps resolving from the Host
        // header, so the redirect_uri above is unaffected.
        $middleware->trustProxies(at: [
            '127.0.0.0/8',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ], headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PORT);

        // Maintenance is enforced inside `web` instead, where the session tells
        // an admin apart from everyone else (see EnforceMaintenanceMode).
        $middleware->remove(PreventRequestsDuringMaintenance::class);

        $middleware->web(append: [
            EnforceMaintenanceMode::class,
            HandleInertiaRequests::class,
            SetDefaultNarrationOrigin::class,
            StampLastSeen::class,
            MarkPushedInboxRowRead::class,
        ]);

        $middleware->alias([
            'block-demo-writes' => BlockDemoWrites::class,
            'devtools' => EnsureDevtoolsAccess::class,
            'inertia-etag' => SetInertiaEtag::class,
            'onboarded' => EnsureOnboarded::class,
        ]);

        // Strava POSTs the webhook with no session/CSRF token; it is guarded by
        // the callback token + subscription id in the controller instead.
        // client-errors is exempt too: it's low-risk telemetry guarded by an IP
        // rate limiter, and a global JS error handler may fire without a token.
        $middleware->validateCsrfTokens(except: [
            'strava/webhook/*',
            'telegram/webhook',
            'client-errors',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['api_key', 'access_token', 'refresh_token']);

        $exceptions->report(function (Throwable $e): void {
            NewExceptionLedger::recordServer($e);
        });
    })->create();
