<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use App\Http\Middleware\RoleMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {

        // CORS for React / POS
        $middleware->prepend(HandleCors::class);

        //  REGISTER MIDDLEWARE ALIASES
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'pos.session' => \App\Http\Middleware\EnsurePosSessionActive::class,
            'auth.accesskey' => \App\Http\Middleware\AuthAccessKey::class,
        ]);

        //  STOP redirect to route('login') for API
        $middleware->redirectGuestsTo(function (Request $request) {
            return null;
        });

    })
    ->withExceptions(function (Exceptions $exceptions): void {

        // API-friendly unauthenticated response
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Unauthenticated'
                ], 401);
            }
        });

    })
    ->create();
