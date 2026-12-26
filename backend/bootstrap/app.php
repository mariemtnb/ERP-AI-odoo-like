<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureFeature;
use App\Http\Middleware\EnsureModuleAccess;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SpeakUserLanguage;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Security headers on every response.
        $middleware->append(SecurityHeaders::class);
        // Messages in the language of the screen.
        $middleware->append(SpeakUserLanguage::class);
        // In production the API sits behind nginx and Caddy (HTTPS). Only the
        // scheme and port are taken from them: client IPs are not, because a
        // client-supplied X-Forwarded-For would let it dodge the login lockout.
        // No login page to send API guests to (the SPA has its own).
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        $middleware->alias([
            'role' => EnsureRole::class,
            // Finer-grained successor to `role:`; existing routes keep theirs
            // until each module is migrated deliberately.
            'can.perm' => EnsurePermission::class,
            'feature' => EnsureFeature::class,
            'active' => EnsureActiveUser::class,
            // Enforces a custom role's module allowlist; a no-op for built-ins.
            'module.access' => EnsureModuleAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
        // An API call without a valid token is a 401, whatever its Accept
        // header: there is no login page to redirect to.
        $exceptions->render(fn (\Illuminate\Auth\AuthenticationException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'Unauthenticated.'], 401)
            : null);
    })->create();
