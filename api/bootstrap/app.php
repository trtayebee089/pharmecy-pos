<?php

use App\Http\Middleware\EnsureCustomer;
use App\Http\Middleware\EnsureRider;
use App\Http\Middleware\EnsureStaff;
use App\Http\Middleware\Idempotent;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\PasswordFresh;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // No cookie sessions on the API: the POS, rider app and customer apps all use bearer tokens.
        // Every API request works for one pharmacy, chosen before sessions and auth run.
        $middleware->prependToGroup('api', IdentifyTenant::class);
        $middleware->alias([
            'idempotent' => Idempotent::class, 'password.fresh' => PasswordFresh::class,
            'staff' => EnsureStaff::class, 'customer' => EnsureCustomer::class, 'rider' => EnsureRider::class,
        ]);
        // An API has no login page: unauthenticated requests get 401 JSON.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
