<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Wanaan Office' }}</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#4f46e5">
    <script>
        // "Install app": shown only when Chrome/Edge offer to install this site and it isn't installed yet.
        (() => {
            let prompt = null;
            const show = () => document.querySelectorAll('[data-install-app]').forEach((b) => { b.hidden = !prompt; });
            window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); prompt = e; show(); });
            window.addEventListener('appinstalled', () => { prompt = null; show(); });
            window.installApp = async () => { if (!prompt) return; prompt.prompt(); try { await prompt.userChoice; } catch (e) {} prompt = null; show(); };
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('head')
</head>
<body>
<div class="wrap">
    @auth
        @php
            $openQuestions = \App\Models\Question::whereNull('answered_at')->count();
            $waitingIdeas = \App\Models\Idea::where('status', 'wait')->count();
        @endphp
        <header class="top">
            <div class="brand">Wanaan Office <small>Your AI team, one desk each</small></div>
            <nav class="tabs" aria-label="Pages">
                <a href="{{ route('office') }}" @if(request()->routeIs('office')) aria-current="page" @endif>Office</a>
                <a href="{{ route('office.3d') }}" @if(request()->routeIs('office.3d')) aria-current="page" @endif>3D office</a>
                <a href="{{ route('facts') }}" @if(request()->routeIs('facts')) aria-current="page" @endif>Facts</a>
                <a href="{{ route('questions') }}" @if(request()->routeIs('questions')) aria-current="page" @endif>Questions @if($openQuestions)<span class="n">{{ $openQuestions }}</span>@endif</a>
                <a href="{{ route('ideas') }}" @if(request()->routeIs('ideas')) aria-current="page" @endif>IT board @if($waitingIdeas)<span class="n">{{ $waitingIdeas }}</span>@endif</a>
                @php $planWaiting = \App\Models\PlanPage::where('status', 'planned')->count(); @endphp
                <a href="{{ route('plan') }}" @if(request()->routeIs('plan')) aria-current="page" @endif>Website plan @if($planWaiting)<span class="n">{{ $planWaiting }}</span>@endif</a>
                <a href="{{ route('reports') }}" @if(request()->routeIs('reports*')) aria-current="page" @endif>Monthly reports</a>
                @php $latestUpdate = app(\App\Office\Updates\UpdateLog::class)->latestKey(); @endphp
                <a href="{{ route('updates') }}" @if(request()->routeIs('updates*')) aria-current="page" @endif @if($latestUpdate) data-updates-latest="{{ $latestUpdate }}" @endif>What's new <span class="dot-new" data-updates-dot hidden></span><span class="sr-only" data-updates-dot-label hidden>(something new)</span></a>
                @can('owner')
                    <a href="{{ route('users') }}" @if(request()->routeIs('users')) aria-current="page" @endif>Users</a>
                    <a href="{{ route('settings') }}" @if(request()->routeIs('settings')) aria-current="page" @endif>Settings</a>
                @endcan
                <button type="button" data-install-app hidden onclick="window.installApp()">Install app</button>
                <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Sign out</button></form>
            </nav>
        </header>
    @endauth

    @if (session('status'))
        <div class="flash" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="err" role="alert">{{ $errors->first() }}</div>
    @endif

    {{ $slot ?? '' }}
    @yield('content')
</div>
</body>
</html>
