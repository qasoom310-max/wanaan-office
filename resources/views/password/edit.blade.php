@extends('layouts.app', ['title' => 'Password · '.config('office.company.office_name')])

@section('content')
    <form method="POST" action="{{ route('password.update') }}" class="panel" style="max-width:420px">
        @csrf @method('PUT')
        <b>Choose your own password</b>
        <p class="muted" style="margin:0">At least 12 characters.</p>
        <x-password-field name="current_password" label="Current (one-time) password" />
        <x-password-field name="password" label="New password" autocomplete="new-password" />
        <x-password-field name="password_confirmation" label="New password again" autocomplete="new-password" />
        <button class="btn" type="submit">Save password</button>
    </form>
@endsection
