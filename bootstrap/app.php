<?php

use App\Http\Controllers\ImageProxyController;
use App\Http\Controllers\ServiceWorkerController;
use App\Http\Controllers\WebSubCallbackController;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Outside the `web` group: no session or cookies, so these responses stay cacheable.
            Route::get('img/{signature}/{encodedUrl}', ImageProxyController::class)
                ->where(['signature' => '[0-9a-f]{32}', 'encodedUrl' => '[A-Za-z0-9_-]+'])
                ->name('image-proxy');
            Route::get('sw.js', ServiceWorkerController::class)->name('service-worker');

            // WebSub hubs call back here (the path token authorizes).
            Route::get('websub/{feed}/{token}', [WebSubCallbackController::class, 'verify'])
                ->whereNumber('feed')->where('token', '[0-9a-f]{32}')
                ->middleware('throttle:120,1')
                ->name('websub.callback');
            Route::post('websub/{feed}/{token}', [WebSubCallbackController::class, 'notify'])
                ->whereNumber('feed')->where('token', '[0-9a-f]{32}')
                ->middleware('throttle:120,1')
                ->name('websub.notify');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // Changing the password signs out all other devices.
        $middleware->authenticateSessions();

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SecurityHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
