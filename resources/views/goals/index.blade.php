@extends('layouts.app', ['title' => 'Goals · '.config('office.company.office_name')])

@section('content')
    <p class="muted" style="margin:0;max-width:75ch">Each goal is a monthly target on one of the morning numbers, owned by one manager. When a goal falls behind and nothing is working on it, its manager is woken to start a mission: their own work over days, in a room you can read. {{ $card ? 'Numbers of '.$card->day->format('D j M').'.' : 'The first numbers come tomorrow morning at 5.' }}</p>

    @forelse ($goals as $goal)
        @php $p = $goal->progress($card); @endphp
        <section class="panel" style="margin-top:16px">
            <div class="row-h">
                <h2 style="margin:0">{{ $goal->title }}</h2>
                <span class="chip {{ $goal->status === 'active' ? ($p['behind'] ? 'w' : '') : '' }}">{{ $goal->status === 'paused' ? 'Paused' : ($p['value'] === null ? 'No number yet' : ($p['old'] !== null ? 'Not read today' : ($p['behind'] ? 'Behind' : 'On pace'))) }}</span>
            </div>
            <p style="margin:6px 0">
                @if ($p['value'] !== null)
                    <b>{{ number_format($p['value']) }}</b> of {{ number_format($p['target']) }} this month · {{ $p['old'] !== null ? 'on '.$p['old']->format('D j M').'; the ERP did not answer today, asked again every half hour' : 'should be '.number_format($p['expected']).' by today' }}
                @else
                    Target {{ number_format($p['target']) }} this month
                @endif
                · <span class="muted">{{ $team->exists($goal->agent) ? $team->label($goal->agent) : $goal->agent }}</span>
            </p>
            @if ($p['value'] !== null)
                <span class="spend-bar" aria-hidden="true"><span style="width:{{ min(100, round(($p['share'] ?? 0) * 100)) }}%"></span></span>
            @endif
            <p class="muted small" style="margin:6px 0">{{ $metrics[$goal->metric] ?? $goal->metric }}</p>

            <div class="list">
                @forelse ($missions->get((string) $goal->id, collect()) as $mission)
                    @include('goals._mission', ['mission' => $mission])
                @empty
                    <p class="muted small">No missions yet.</p>
                @endforelse
            </div>

            <details style="margin-top:8px">
                <summary class="small">Change this goal</summary>
                <form method="POST" action="{{ route('goals.update', $goal) }}" style="display:grid;gap:8px;max-width:560px;margin-top:8px">
                    @csrf
                    @include('goals._fields', ['goal' => $goal])
                    <label class="small"><input type="checkbox" name="paused" value="1" @checked($goal->status === 'paused')> Paused (no alarms, no new missions)</label>
                    <button class="btn" type="submit">Save goal</button>
                </form>
            </details>
        </section>
    @empty
        <div class="panel" style="margin-top:16px"><p class="muted" style="margin:0">No goals yet. Add the first one below.</p></div>
    @endforelse

    @if ($missions->has(''))
        <h2 class="board-h">Missions without a goal</h2>
        <div class="list">
            @foreach ($missions->get('') as $mission)
                @include('goals._mission', ['mission' => $mission])
            @endforeach
        </div>
    @endif

    <section class="panel" style="margin-top:16px">
        <h2>Add a goal</h2>
        <form method="POST" action="{{ route('goals.store') }}" style="display:grid;gap:8px;max-width:560px">
            @csrf
            @include('goals._fields', ['goal' => null])
            <button class="btn" type="submit">Add goal</button>
        </form>
    </section>
@endsection
