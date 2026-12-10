@extends('layouts.app', ['title' => 'Sign in · '.config('office.company.office_name')])

@section('content')
    <form method="POST" action="{{ route('login') }}" class="panel login-box">
        @csrf
        <div class="brand">{{ config('office.company.office_name') }}</div>
        <label>Email<br><input class="field" style="width:100%" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"></label>
        <x-password-field name="password" label="Password" />
        <label class="muted"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
        <button class="btn" type="submit">Sign in</button>
    </form>
@endsection
