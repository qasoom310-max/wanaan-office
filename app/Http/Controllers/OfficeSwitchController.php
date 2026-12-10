<?php

namespace App\Http\Controllers;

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
        // Always the offices' own address, never the host this request happened to use.
        $root = rtrim((string) config('office.offices_url'), '/').$target['path'];
        if (! OfficeSwitch::ready()) {
            return redirect()->away($root.'/login');
        }

        return redirect()->away($root.'/enter?pass='.urlencode($switch->pass($request->user(), $office)));
    }

    /** Arrive from another office: signed in as the same person, when the pass holds. */
    public function enter(Request $request, OfficeSwitch $switch): RedirectResponse
    {
        $user = $switch->check((string) $request->query('pass', ''));
        if ($user === null) {
            return redirect()->route('login')->withErrors(['email' => 'Sign in to this office (the switch could not sign you in).']);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('home');
    }
}
