<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpClient;
use App\Models\McpCode;
use App\Models\McpToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The sign-in that lets Claude connect to the office as a custom connector: OAuth 2.1
 * with PKCE and self-registration, the way claude.ai and Claude Code expect it.
 *
 * Only Claude's own return addresses (and a computer's own, for Claude Code) may
 * register, so nobody can use this page to send a sign-in to their own site. Only an
 * owner can press Allow, and the keys work only while that person is still an owner.
 */
class OAuthController extends Controller
{
    /** Where claude.ai and the Claude apps finish a connector sign-in. */
    public const CLAUDE_REDIRECTS = [
        'https://claude.ai/api/mcp/auth_callback',
        'https://claude.com/api/mcp/auth_callback',
    ];

    private const ACCESS_MINUTES = 60;

    private const REFRESH_DAYS = 30;

    private const CODE_MINUTES = 5;

    /** Tells Claude where to sign in for /mcp (RFC 9728). */
    public function resource(): JsonResponse
    {
        return response()->json([
            'resource' => url('mcp'),
            'authorization_servers' => [url('/')],
            'bearer_methods_supported' => ['header'],
            'resource_name' => config('office.company.office_name'),
        ]);
    }

    /** The sign-in's own description (RFC 8414). */
    public function server(): JsonResponse
    {
        return response()->json([
            'issuer' => url('/'),
            'authorization_endpoint' => route('mcp.authorize'),
            'token_endpoint' => route('mcp.token'),
            'registration_endpoint' => route('mcp.register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['office'],
        ]);
    }

    /** Claude registers itself before the first sign-in (RFC 7591). */
    public function register(Request $request): JsonResponse
    {
        $uris = $request->input('redirect_uris');
        if (! is_array($uris) || $uris === [] || count($uris) > 5) {
            return $this->oauthError('invalid_redirect_uri', 'Give one to five redirect_uris.');
        }
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! self::isAllowedRedirect($uri)) {
                return $this->oauthError('invalid_redirect_uri', 'Only Claude can connect to this office.');
            }
        }

        $client = McpClient::create([
            'client_id' => 'mcp_'.Str::random(40),
            'name' => mb_substr(trim((string) $request->input('client_name', 'Claude')) ?: 'Claude', 0, 200),
            'redirect_uris' => array_values(array_unique($uris)),
        ]);

        return response()->json([
            'client_id' => $client->client_id,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_id_issued_at' => $client->created_at->getTimestamp(),
        ], 201);
    }

    /** Claude's own addresses, or this computer's (Claude Code waits on localhost). */
    public static function isAllowedRedirect(string $uri): bool
    {
        if (in_array($uri, self::CLAUDE_REDIRECTS, true)) {
            return true;
        }
        $parts = parse_url($uri);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'http'
            && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true)
            && ! isset($parts['user'])
            && ! isset($parts['fragment']);
    }

    /** "Allow Claude to work in the office as you?" */
    public function show(Request $request): Response|RedirectResponse
    {
        $asked = $this->readRequest($request);
        if (is_string($asked)) {
            return view('mcp.refused', ['reason' => $asked]);
        }
        if (! $request->user()->isOwner()) {
            return $this->sendBack($asked, ['error' => 'access_denied', 'error_description' => 'Only an owner of the office can connect Claude.']);
        }

        // Never inside another site's frame: Allow must be a press the owner meant.
        return response()->view('mcp.authorize', [
            'client' => $asked['client'],
            'returnTo' => parse_url($asked['redirect_uri'], PHP_URL_HOST),
            'fields' => $request->only(['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource']),
        ])->header('X-Frame-Options', 'DENY')->header('Content-Security-Policy', "frame-ancestors 'none'");
    }

    /** The owner pressed Allow or Cancel. */
    public function decide(Request $request): View|RedirectResponse
    {
        $asked = $this->readRequest($request);
        if (is_string($asked)) {
            return view('mcp.refused', ['reason' => $asked]);
        }
        if (! $request->user()->isOwner() || $request->input('decision') !== 'allow') {
            return $this->sendBack($asked, ['error' => 'access_denied']);
        }

        $code = Str::random(64);
        McpCode::create([
            'code_hash' => McpToken::hash($code),
            'mcp_client_id' => $asked['client']->id,
            'user_id' => $request->user()->id,
            'redirect_uri' => $asked['redirect_uri'],
            'code_challenge' => $asked['code_challenge'],
            'expires_at' => now()->addMinutes(self::CODE_MINUTES),
        ]);

        return $this->sendBack($asked, ['code' => $code]);
    }

    /** Swap the one-time code (or a refresh key) for a key pair. */
    public function token(Request $request): JsonResponse
    {
        return match ($request->input('grant_type')) {
            'authorization_code' => $this->fromCode($request),
            'refresh_token' => $this->fromRefresh($request),
            default => $this->oauthError('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
        };
    }

    private function fromCode(Request $request): JsonResponse
    {
        $client = McpClient::where('client_id', (string) $request->input('client_id'))->first();
        $verifier = (string) $request->input('code_verifier');

        return DB::transaction(function () use ($request, $client, $verifier): JsonResponse {
            $code = McpCode::where('code_hash', McpToken::hash((string) $request->input('code')))->lockForUpdate()->first();

            if ($client === null || $code === null || $code->used_at !== null || $code->expires_at->isPast()
                || $code->mcp_client_id !== $client->id || $code->redirect_uri !== (string) $request->input('redirect_uri')
                || ! self::verifierMatches($verifier, $code->code_challenge)) {
                return $this->oauthError('invalid_grant', 'The code is wrong, used or expired. Connect again.');
            }
            $code->update(['used_at' => now()]);

            if (! $code->user?->isOwner() || $code->user->isDisabled()) {
                return $this->oauthError('invalid_grant', 'This person can no longer connect Claude.');
            }

            return $this->issue($client, $code->user_id);
        });
    }

    private function fromRefresh(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $old = McpToken::where('refresh_hash', McpToken::hash((string) $request->input('refresh_token')))->lockForUpdate()->first();

            if ($old === null || ! $old->isLive() || $old->client?->client_id !== (string) $request->input('client_id')
                || ! $old->user?->isOwner() || $old->user->isDisabled()) {
                return $this->oauthError('invalid_grant', 'This connection has ended. Connect again.');
            }
            // One renewal per refresh key: the old pair stops working.
            $old->update(['revoked_at' => now()]);

            return $this->issue($old->client, $old->user_id);
        });
    }

    private function issue(McpClient $client, int $userId): JsonResponse
    {
        $access = Str::random(64);
        $refresh = Str::random(64);
        McpToken::create([
            'mcp_client_id' => $client->id,
            'user_id' => $userId,
            'access_hash' => McpToken::hash($access),
            'refresh_hash' => McpToken::hash($refresh),
            'access_expires_at' => now()->addMinutes(self::ACCESS_MINUTES),
            'refresh_expires_at' => now()->addDays(self::REFRESH_DAYS),
        ]);

        return response()->json([
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_MINUTES * 60,
            'refresh_token' => $refresh,
            'scope' => 'office',
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public static function verifierMatches(string $verifier, string $challenge): bool
    {
        if (preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) !== 1) {
            return false;
        }

        return hash_equals($challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
    }

    /**
     * The sign-in request, checked: a known app, one of its return addresses, and PKCE.
     * A string is the reason it can't go on (shown on the page, never sent anywhere).
     *
     * @return array{client: McpClient, redirect_uri: string, code_challenge: string, state: ?string}|string
     */
    private function readRequest(Request $request): array|string
    {
        $client = McpClient::where('client_id', (string) $request->input('client_id'))->first();
        $redirect = (string) $request->input('redirect_uri');

        if ($client === null) {
            return 'This connection link is not known here. Remove the connector in Claude and add it again.';
        }
        if (! $client->allowsRedirect($redirect)) {
            return 'This connection link does not match the app that registered. Remove the connector in Claude and add it again.';
        }
        if ($request->input('response_type') !== 'code' || $request->input('code_challenge_method') !== 'S256'
            || preg_match('/^[A-Za-z0-9\-_]{43}$/', (string) $request->input('code_challenge')) !== 1) {
            return 'This connection link is incomplete. Remove the connector in Claude and add it again.';
        }

        return [
            'client' => $client,
            'redirect_uri' => $redirect,
            'code_challenge' => (string) $request->input('code_challenge'),
            'state' => $request->filled('state') ? (string) $request->input('state') : null,
        ];
    }

    /**
     * @param  array{client: McpClient, redirect_uri: string, code_challenge: string, state: ?string}  $asked
     * @param  array<string, string>  $params
     */
    private function sendBack(array $asked, array $params): RedirectResponse
    {
        if ($asked['state'] !== null) {
            $params['state'] = $asked['state'];
        }
        $params['iss'] = url('/');
        $glue = str_contains($asked['redirect_uri'], '?') ? '&' : '?';

        return redirect()->away($asked['redirect_uri'].$glue.http_build_query($params));
    }

    private function oauthError(string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], 400, ['Cache-Control' => 'no-store']);
    }
}
