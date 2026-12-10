<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Office\OfficeSwitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OfficeSwitchController extends Controller
{
    /** Leave this office for another, carrying a one-minute pass. */
    public function go(Request $request, string $office, OfficeSwitch $switch): RedirectResponse
    {
        $target = OfficeSwitch::others()[$office] ?? abort(404);
        $root = $request->getSchemeAndHttpHost().$target['path'];
        if (! OfficeSwitch::ready()) {
            return redirect()->away($root.'/login');
        }

        return redirect()->away($root.'/enter?pass='.urlencode($switch->pass($request->user()->email, $office)));
    }

    /** Arrive from another office: signed in as the same person, when the pass holds. */
    public function enter(Request $request, OfficeSwitch $switch): RedirectResponse
    {
        $email = $switch->check((string) $request->query('pass', ''));
        $user = $email !== null ? User::where('email', $email)->whereNull('disabled_at')->first() : null;
        if ($user === null) {
            return redirect()->route('login')->withErrors(['email' => 'Sign in to this office (the switch could not sign you in).']);
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        return redirect()->route('home');
    }
}
