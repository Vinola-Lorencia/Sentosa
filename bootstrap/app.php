<?php

use App\Http\Controllers\WhatsAppController;
use App\Http\Middleware\NormalizeRupiahInput;
use App\Http\Middleware\RoleMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')->group(function () {
                Route::get('/webhook/whatsapp', function (Request $request) {
                    if ($request->query('hub_mode') === 'subscribe' &&
                        $request->query('hub_verify_token') === env('META_VERIFY_TOKEN')) {
                        return response($request->query('hub_challenge'), 200);
                    }

                    return response('Forbidden', 403);
                });
                Route::post('/webhook/whatsapp', [WhatsAppController::class, 'handle']);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => RoleMiddleware::class,
        ]);

        $middleware->web(append: [
            NormalizeRupiahInput::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
