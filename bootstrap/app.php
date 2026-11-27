<?php

use App\Http\Middleware\AutoLoginLocal;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectToSetup;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'theme']);

        // `auth` runs before web-group middleware, so guests on a fresh install
        // must be sent to setup here rather than by RedirectToSetup.
        $middleware->redirectGuestsTo(
            fn () => RedirectToSetup::adminExists() ? route('login') : route('setup.show'),
        );

        // Change sets save values exactly as typed: no trimming, and '' stays an empty string, not NULL.
        // Upload chunks are raw bytes, never inspected as form or JSON input.
        $verbatim = fn (Request $request) => $request->is('api/c/*/tables/*/changes') || $request->is('api/c/*/transfers/*/upload');
        // Database names are kept exactly too, so a name with a trailing space can still be typed to confirm a drop.
        $databaseNames = fn (Request $request) => preg_match('#^api/c/[^/]+/databases(/[^/]+(/(rename|collation))?)?$#', $request->path()) === 1;
        // Table names too (and a cleared comment stays '' rather than NULL).
        $tableNames = fn (Request $request) => $request->is('api/c/*/table-actions/*') || $request->is('api/c/*/tables/*/admin');
        $middleware->trimStrings(except: [$verbatim, $databaseNames, $tableNames]);
        $middleware->convertEmptyStringsToNull(except: [$verbatim, $tableNames]);

        // DBZUPER_AUTO_LOGIN: must sign in before `auth` checks, so it is ordered just ahead of it.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AutoLoginLocal::class);

        $middleware->web(append: [
            AutoLoginLocal::class,
            RedirectToSetup::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
