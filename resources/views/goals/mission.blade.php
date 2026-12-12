@extends('layouts.app', ['title' => 'Mission · '.config('office.company.office_name')])

@section('content')
    <p style="margin:0"><a href="{{ route('goals') }}">← Goals</a></p>
    <div class="row-h" style="margin-top:8px">
        <h1 style="margin:0">{{ $mission->title }}</h1>
        <span class="chip {{ $mission->status === 'blocked' ? 'w' : '' }}">{{ \App\Models\Mission::STATUSES[$mission->status] ?? $mission->status }}</span>
    </div>
    <p class="muted">
        {{ $team->exists($mission->agent) ? $team->label($mission->agent) : $mission->agent }}
        @if ($mission->goal) · {{ $mission->goal->line($card) }}@endif
    </p>

    <section class="panel">
        <h2>Plan</h2>
        <div class="report-body">{!! \Illuminate\Support\Str::markdown($mission->plan, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
        @if ($mission->isLive())
            <p><b>{{ $mission->status === 'blocked' ? 'Waiting for' : 'Next step' }}:</b> {{ $mission->status === 'blocked' ? $mission->blocked_on : $mission->next_step }}
                @if ($mission->wake_at)<span class="muted">· wakes {{ $mission->wake_at->diffForHumans() }}</span>@endif</p>
            <form method="POST" action="{{ route('goals.mission.drop', $mission) }}" onsubmit="return confirm('Stop this mission? It will not wake up again.')">
                @csrf
                <button class="btn ghost sm" type="submit">Stop this mission</button>
            </form>
        @else
            <p><b>Result:</b> {{ $mission->result }}</p>
        @endif
    </section>

    <section class="chat room" id="room" data-channel="{{ $mission->channel() }}" style="margin-top:16px">
        <div class="chat-h">
            <b>Mission room</b>
            <span class="tag">Only you can read it · the manager works here and wakes up by itself</span>
            <span class="tools"><span class="count" data-count></span><button class="btn ghost sm" type="button" data-big>Bigger</button></span>
        </div>
        <div class="msgs-wrap"><div class="msgs" data-msgs aria-live="polite"></div><button type="button" class="jump" data-jump hidden>↓ New messages</button></div>
        @include('office._compose', ['placeholder' => 'Tell the manager something about this mission…'])
    </section>

    <script type="application/json" id="office-data">{!! json_encode($officeData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endsection
