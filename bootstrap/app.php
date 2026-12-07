<?php

use App\Http\Middleware\EnsureAuthenticated;
use App\Http\Middleware\EnsureRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'auth.api' => EnsureAuthenticated::class,
            'role' => EnsureRole::class,
        ]);

        // Backend hanya diakses melalui proxy frontend (tidak didedahkan terus ke internet),
        // jadi percaya X-Forwarded-* untuk IP sebenar pengguna dalam audit log.
        $middleware->trustProxies(at: '*');

        // Login dev dipanggil terus oleh ujian E2E (tanpa Sec-Fetch-Site). Laluan ini tidak wujud dalam produksi.
        $middleware->preventRequestForgery(except: ['api/auth/dev-login']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
