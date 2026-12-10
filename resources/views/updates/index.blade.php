@extends('layouts.app', ['title' => "What's new · ".config('office.company.office_name')])

@section('content')
    <div data-updates-page="{{ $latest }}" style="display:grid;gap:4px">
        <h1 style="margin:0;font-size:22px;font-weight:700">What's new</h1>
        <p class="muted" style="margin:0">Every change made to the office, newest first.</p>
    </div>

    <form class="upd-tools" method="GET" action="{{ route('updates') }}" role="search">
        @if ($area !== '')<input type="hidden" name="area" value="{{ $area }}">@endif
        <input class="field" type="search" name="search" value="{{ $search }}" maxlength="100" placeholder="Search the updates…" aria-label="Search the updates">
        @if ($areas !== [])
            <nav class="upd-areas" aria-label="Filter by part of the office">
                <a href="{{ route('updates', array_filter(['search' => $search])) }}" @if($area === '') aria-current="page" @endif>All</a>
                @foreach ($areas as $key => $label)
                    <a href="{{ route('updates', array_filter(['area' => $key, 'search' => $search])) }}" @if($area === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        @endif
    </form>

    @forelse ($days as $day => $entries)
        <h2 class="upd-day">{{ $entries->first()->date->format('j M Y') }}</h2>
        <div class="list">
            @foreach ($entries as $entry)
                <article class="upd" data-update="{{ $entry->key }}">
                    <div class="upd-h">
                        <h2>{{ $entry->title }}</h2>
                        <span class="chip">{{ $entry->areaLabel() }}</span>
                    </div>
                    <ul>
                        @foreach ($entry->points as $point)
                            <li>{{ $point }}</li>
                        @endforeach
                    </ul>
                    @if ($entry->hasFullStory())
                        <div class="upd-more">
                            <a href="{{ route('updates.show', $entry->key) }}">Full explanation and guide</a>
                            @if ($entry->images !== [])<span class="muted"> · with pictures</span>@endif
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @empty
        <div class="panel"><p class="muted" style="margin:0">
            @if ($search !== '' || $area !== '')
                Nothing matches. <a href="{{ route('updates') }}" style="color:var(--accent)">Show every update</a>
            @else
                No updates yet.
            @endif
        </p></div>
    @endforelse

    @if ($hidden > 0)
        <div><a class="btn ghost" href="{{ route('updates', array_filter(['area' => $area, 'search' => $search, 'older' => 1])) }}">Show older updates ({{ $hidden }})</a></div>
    @endif
@endsection
