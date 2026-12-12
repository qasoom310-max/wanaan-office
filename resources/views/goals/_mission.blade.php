<a class="row" href="{{ route('goals.mission', $mission) }}" style="color:inherit;text-decoration:none">
    <div class="row-h"><b>{{ $mission->title }}</b><span class="chip {{ $mission->status === 'blocked' ? 'w' : '' }}">{{ \App\Models\Mission::STATUSES[$mission->status] ?? $mission->status }}</span></div>
    <div class="meta">
        <span>{{ $team->exists($mission->agent) ? $team->label($mission->agent) : $mission->agent }}</span>
        @if ($mission->isLive())
            <span>{{ $mission->status === 'blocked' ? 'Waiting for: '.\Illuminate\Support\Str::limit($mission->blocked_on, 80) : 'Next: '.\Illuminate\Support\Str::limit($mission->next_step, 80) }}</span>
            @if ($mission->wake_at)<span>Wakes {{ $mission->wake_at->diffForHumans() }}</span>@endif
        @else
            <span>{{ \Illuminate\Support\Str::limit($mission->result, 100) }}</span>
        @endif
    </div>
</a>
