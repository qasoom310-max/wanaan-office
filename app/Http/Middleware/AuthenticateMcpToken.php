<?php

namespace App\Http\Middleware;

use App\Models\McpToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * /mcp answers only to a live key from the connector sign-in, and only while the person
 * who signed in is still an owner and not switched off. Anything else gets the 401 that
 * tells Claude where to sign in.
 */
class AuthenticateMcpToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) $request->bearerToken();
        $token = $secret !== '' ? McpToken::with('user')->where('access_hash', McpToken::hash($secret))->first() : null;

        if ($token === null || $token->revoked_at !== null || $token->access_expires_at->isPast()
            || $token->user === null || ! $token->user->isOwner() || $token->user->isDisabled()) {
            return response()->json(['error' => 'invalid_token', 'error_description' => 'Sign in again.'], 401, [
                'WWW-Authenticate' => 'Bearer resource_metadata="'.url('.well-known/oauth-protected-resource').'", error="invalid_token"',
            ]);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        Auth::setUser($token->user);

        return $next($request);
    }
}
