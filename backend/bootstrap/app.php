<?php

use App\Http\Controllers\StorefrontController;
use App\Http\Middleware\BlockBots;
use App\Support\Throttle;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Pagine prodotto e categoria pronte per Google (vedi App\Support\StorefrontPage): senza il gruppo
        // «web», quindi senza sessione né cookie. Ci arrivano dal .htaccess del negozio.
        then: function () {
            Route::get('/prodotti/{slug}', [StorefrontController::class, 'product'])->where('slug', '[A-Za-z0-9_-]+');
            Route::get('/categoria/{slug}', [StorefrontController::class, 'category'])->where('slug', '[A-Za-z0-9_-]+');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'bot.guard' => BlockBots::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Limiti di richieste superati sulle API: messaggio in italiano sotto la
        // chiave `form`, così il frontend lo mostra come errore generale del form.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $message = Throttle::message((int) ($e->getHeaders()['Retry-After'] ?? 60));

            return response()->json([
                'message' => $message,
                'errors' => ['form' => [$message]],
            ], 429, $e->getHeaders());
        });
    })->create();
