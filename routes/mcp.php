<?php

use App\Http\Controllers\Mcp\McpController;
use App\Http\Controllers\Mcp\OAuthController;
use App\Http\Middleware\AuthenticateMcpToken;
use Illuminate\Support\Facades\Route;

/*
 * Claude as a custom connector: the MCP server at /mcp and the sign-in Claude uses to
 * reach it. No session or cookies here (Claude calls from its own servers); the
 * sign-in page itself (/oauth/authorize) is in web.php, behind the office's own login.
 */

Route::middleware('throttle:60,1')->group(function () {
    Route::get('.well-known/oauth-protected-resource', [OAuthController::class, 'resource'])->name('mcp.resource');
    Route::get('.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'resource']);
    Route::get('.well-known/oauth-authorization-server', [OAuthController::class, 'server'])->name('mcp.server');
    Route::get('.well-known/openid-configuration', [OAuthController::class, 'server']);
    Route::post('oauth/token', [OAuthController::class, 'token'])->name('mcp.token');
});
Route::post('oauth/register', [OAuthController::class, 'register'])->middleware('throttle:10,1')->name('mcp.register');

Route::middleware([AuthenticateMcpToken::class, 'throttle:240,1'])->group(function () {
    Route::post('mcp', [McpController::class, 'handle'])->name('mcp');
    Route::match(['get', 'delete'], 'mcp', [McpController::class, 'stream']);
});
