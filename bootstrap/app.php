<?php

use App\Http\Middleware\KickOfficeTimer;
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
        // Claude's connector (/mcp and its sign-in) and what the ERP's pages call:
        // outside the web group, no session or CSRF.
        then: function (): void {
            Route::group([], __DIR__.'/../routes/mcp.php');
            Route::group([], __DIR__.'/../routes/erp.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The office's own timer while someone has it open (see KickOfficeTimer).
        $middleware->appendToGroup('web', KickOfficeTimer::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'mcp', 'oauth/token', 'oauth/register') || $request->expectsJson(),
        );
    })->create();
