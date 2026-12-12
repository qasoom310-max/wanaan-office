<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpToken;
use Illuminate\Http\RedirectResponse;

/** An owner ends a Claude connection from Settings: its keys stop working at once. */
class ConnectionController extends Controller
{
    public function destroy(McpToken $token): RedirectResponse
    {
        $token->update(['revoked_at' => now()]);

        return redirect()->to(route('settings').'#claude')->with('status', 'Disconnected. That Claude has to sign in again to reach the office.');
    }
}
