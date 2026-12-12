<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Where this office lives: "" on its own address, "/kaleem" under another office's. --}}
    <meta name="office-base" content="{{ rtrim(request()->getBaseUrl(), '/') }}">
    <title>{{ $title ?? config('office.company.office_name') }}</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="manifest" href="{{ route('manifest') }}">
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
            $me = auth()->user();
            $isBoss = $me->isBoss();
            $approver = \App\Office\Website\WebsiteWork::mayApprove($me);
            // One counter only: what needs this person.
            $needsMe = $isBoss
                ? \App\Models\Question::whereNull('answered_at')->count() + \App\Models\Idea::whereIn('status', ['wait', 'rethink'])->count()
                    + \App\Models\PlanPage::where('status', 'planned')->count() + \App\Models\WebJob::where('status', 'owner')->count()
                : 0;
            $changesWaiting = $approver ? \App\Models\WebChange::awaitingCheck()->count() : 0;
        @endphp
        <header class="top">
            @php $otherOffices = $me->isOwner() && \App\Office\OfficeSwitch::ready() ? \App\Office\OfficeSwitch::others() : []; @endphp
            <div class="brand">@if ($otherOffices)<details class="office-switch">
                    <summary title="Change office">{{ config('office.company.office_name') }} <span aria-hidden="true">▾</span></summary>
                    <div class="office-switch-menu" role="menu">
                        <span class="muted small">Change office</span>
                        @foreach ($otherOffices as $key => $other)
                            <a role="menuitem" href="{{ route('switch', $key) }}">{{ $other['name'] }} Office</a>
                        @endforeach
                    </div>
                </details>@else{{ config('office.company.office_name') }}@endif <small>{{ $me->name }} · {{ $isBoss ? 'Owner' : ($approver ? 'Website approvals' : 'Staff') }}</small></div>
            <nav class="tabs" aria-label="Pages">
                @if ($isBoss)
                    <a href="{{ route('desk') }}" @if(request()->routeIs('desk')) aria-current="page" @endif>My desk @if($needsMe)<span class="n">{{ $needsMe }}</span>@endif</a>
                    <a href="{{ route('goals') }}" @if(request()->routeIs('goals*')) aria-current="page" @endif>Goals</a>
                @endif
                @if ($approver && ! $isBoss)
                    <a href="{{ route('website') }}" @if(request()->routeIs('website*')) aria-current="page" @endif>My approvals @if($changesWaiting)<span class="n">{{ $changesWaiting }}</span>@endif</a>
                @endif
                <a href="{{ route('office') }}" @if(request()->routeIs('office', 'office.3d')) aria-current="page" @endif>Office</a>
                @if ($isBoss)
                    <a href="{{ route('website') }}" @if(request()->routeIs('website*')) aria-current="page" @endif>Website</a>
                @endif
                @can('owner')
                    <a href="{{ route('library') }}" @if(request()->routeIs('library', 'facts', 'questions', 'ideas', 'plan', 'reports*')) aria-current="page" @endif>Library</a>
                @endcan
                <button type="button" data-install-app hidden onclick="window.installApp()">Install app</button>
            </nav>
            @php $latestUpdate = app(\App\Office\Updates\UpdateLog::class)->latestKey(); @endphp
            <div class="top-icons">
                @can('owner')
                    <a class="top-icon" href="{{ route('settings') }}" title="Setup: settings and users" @if(request()->routeIs('settings', 'users')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h0a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51h0a1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v0a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                        <span class="sr-only">Setup</span>
                    </a>
                @endcan
                <a class="top-icon" href="{{ route('updates') }}" title="What's new" @if(request()->routeIs('updates*')) aria-current="page" @endif @if($latestUpdate) data-updates-latest="{{ $latestUpdate }}" @endif>
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.34 15.84c-.688-.06-1.386-.09-2.09-.09H7.5a4.5 4.5 0 1 1 0-9h.75c.704 0 1.402-.03 2.09-.09m0 9.18c.253.962.584 1.892.985 2.783.247.55.06 1.21-.463 1.511l-.657.38c-.551.318-1.26.117-1.527-.461a20.845 20.845 0 0 1-1.44-4.282m3.102.069a18.03 18.03 0 0 1-.59-4.59c0-1.586.205-3.124.59-4.59m0 9.18a23.848 23.848 0 0 1 8.835 2.535M10.34 6.66a23.847 23.847 0 0 0 8.835-2.535m0 0A23.74 23.74 0 0 0 18.795 3m.38 1.125a23.91 23.91 0 0 1 1.014 5.395m-1.014 8.855c-.118.38-.245.754-.38 1.125m.38-1.125a23.91 23.91 0 0 0 1.014-5.395m0-3.46c.495.413.811 1.035.811 1.73 0 .695-.316 1.317-.811 1.73m0-3.46a24.347 24.347 0 0 1 0 3.46"/></svg>
                    <span class="sr-only">What's new</span><span class="dot-new" data-updates-dot hidden></span><span class="sr-only" data-updates-dot-label hidden>(something new)</span>
                </a>
                <form method="POST" action="{{ route('logout') }}">@csrf
                    <button class="top-icon" type="submit" title="Sign out" aria-label="Sign out">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h3"/><path d="M15 7l5 5-5 5"/><path d="M20 12H9"/></svg>
                    </button>
                </form>
            </div>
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
