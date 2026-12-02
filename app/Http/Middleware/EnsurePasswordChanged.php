<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone signing in with a one-time password must choose their own first.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        // A user the owner turned off is signed out at once.
        if ($request->user()?->disabled_at !== null) {
            \Illuminate\Support\Facades\Auth::logout();
            $request->session()->invalidate();

            return redirect()->route('login')->withErrors(['email' => 'This account has been turned off.']);
        }

        if ($request->user()?->must_change_password && ! $request->routeIs('password.*', 'logout')) {
            return redirect()->route('password.edit');
        }

        return $next($request);
    }
}
