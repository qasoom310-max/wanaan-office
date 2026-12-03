<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Users (owner only): add people to the office, reset a password, make someone an
 * owner or staff, and turn an account off. Accounts are never deleted — their
 * messages stay part of the office's history. A new or reset account gets a
 * one-time password shown once to the owner, and must choose its own at first sign-in.
 */
class UserController extends Controller
{
    public function index(): View
    {
        return view('users.index', [
            'users' => User::query()->orderByDesc('is_owner')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in(['staff', 'owner'])],
        ]);

        $password = self::temporaryPassword();
        $user = new User(['name' => trim($data['name']), 'email' => Str::lower(trim($data['email'])), 'password' => $password]);
        $user->forceFill(['is_owner' => $data['role'] === 'owner', 'must_change_password' => true])->save();

        return back()->with('status', "Added {$user->name}. Give them this one-time password (shown only now): {$password} — they choose their own at first sign-in.");
    }

    public function resetPassword(User $user): RedirectResponse
    {
        $password = self::temporaryPassword();
        $user->forceFill(['password' => $password, 'must_change_password' => true])->save();

        return back()->with('status', "New one-time password for {$user->name} (shown only now): {$password}");
    }

    public function role(Request $request, User $user): RedirectResponse
    {
        $role = $request->validate(['role' => ['required', Rule::in(['staff', 'owner'])]])['role'];
        if ($role === 'staff' && $user->isOwner() && $this->activeOwners() <= 1) {
            return back()->withErrors(['role' => 'The office needs at least one owner.']);
        }
        if ($user->is(Auth::user()) && $role === 'staff') {
            return back()->withErrors(['role' => 'You cannot remove your own owner role.']);
        }

        $user->forceFill(['is_owner' => $role === 'owner'])->save();

        return back()->with('status', "{$user->name} is now ".($role === 'owner' ? 'an owner' : 'staff').'.');
    }

    /** Let a member of staff (Mohmd) approve and put back website changes, or stop it. */
    public function website(User $user): RedirectResponse
    {
        $user->forceFill(['approves_website' => ! $user->approves_website])->save();

        return back()->with('status', $user->approves_website ? "{$user->name} can now approve and put back website changes." : "{$user->name} no longer approves website changes.");
    }

    public function toggle(User $user): RedirectResponse
    {
        if ($user->is(Auth::user())) {
            return back()->withErrors(['user' => 'You cannot turn off your own account.']);
        }
        if (! $user->isDisabled() && $user->isOwner() && $this->activeOwners() <= 1) {
            return back()->withErrors(['user' => 'The office needs at least one owner.']);
        }

        $user->forceFill(['disabled_at' => $user->isDisabled() ? null : now()])->save();

        return back()->with('status', $user->isDisabled() ? "{$user->name} is turned off and cannot sign in." : "{$user->name} can sign in again.");
    }

    private function activeOwners(): int
    {
        return User::query()->where('is_owner', true)->whereNull('disabled_at')->count();
    }

    /** Easy to read out or type: no 0/O or 1/l look-alikes. */
    private static function temporaryPassword(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 12; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $out;
    }
}
