<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        // SPA autentica no canal com o token do Sanctum.
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Aplica o limitador "api" (definido em AppServiceProvider) a todo
        // o grupo de rotas da API, que antes rodava sem nenhum limite.
        $middleware->throttleApi();

        $middleware->alias([
            'validate.subscription' => \App\Http\Middleware\ValidateSubscription::class,
            // Respeita AUTH_REQUIRE_EMAIL_VERIFICATION.
            'verified' => \App\Http\Middleware\EnsureEmailIsVerified::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
