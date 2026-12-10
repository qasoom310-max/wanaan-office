@extends('layouts.app', ['title' => 'Website work · '.config('office.company.office_name')])

@php
    $asker = fn ($job) => $job->agent && $team->exists($job->agent) ? $team->label($job->agent) : ($job->user?->name ?? 'Someone');
    $titles = [
        'owner' => 'Needs the owner',
        'mohmd' => 'With Mohmd',
        'refused' => 'Refused, back with the asker',
        'new' => 'With the IT Manager now',
        'waiting' => 'Waiting for a check',
        'done' => 'Finished',
    ];
    $describe = function ($change) {
        $a = (array) $change->after;
        $b = (array) $change->before;

        return match ($change->kind) {
            'text' => ['Was: '.($b['old'] ?? ''), 'Becomes: '.($a['new'] ?? '')],
            'seo' => collect($a)->map(fn ($v, $k) => ucfirst($k).': '.(($b[$k] ?? '') !== '' ? '"'.$b[$k].'" → ' : '').'"'.$v.'"')->values()->all(),
            'draft' => ['Blog draft: '.($a['title'] ?? '')],
            'status' => [($a['status'] ?? '') === 'publish' ? 'Publish it' : 'Take it back to draft'],
            'price' => collect($a)->map(fn ($v, $k) => str_replace('_', ' ', ucfirst($k)).': '.($b[$k] ?? '—').' → '.($v === '' ? 'none' : $v))->values()->all(),
            default => [],
        };
    };
@endphp

@section('content')
    @php $waitingCount = $waiting->count(); @endphp
    <div class="desk-h">
        <div>
            <h1>{{ auth()->user()->isBoss() ? 'Website' : 'My approvals' }}</h1>
            <p class="muted lead">Work on {{ $site ?: 'the website' }} that the team asks the IT Manager for. He does it, or refuses it with a reason so the one who asked can change it. Texts, Google titles and blog drafts go live at once; the home page, products, prices and publishing wait for a check here. Every change can be put back.</p>
        </div>
        <p class="desk-status {{ $waitingCount ? 'busy' : '' }}" role="status">@if($waitingCount)<b>{{ $waitingCount }} {{ \Illuminate\Support\Str::plural('change', $waitingCount) }}</b> waiting for a check @else Nothing waits for a check. @endif</p>
    </div>

    @if ($seoWeek !== [])
        @php($counts = collect($seoWeek)->countBy('state'))
        <section class="panel seo-week" aria-labelledby="seo-week-h">
            <h2 id="seo-week-h" class="board-h" style="margin:0">SEO this week</h2>
            <p class="seo-week-counts">
                <span>✅ {{ $counts['done'] ?? 0 }} done</span>
                <span>⏳ {{ $counts['working'] ?? 0 }} working</span>
                <span>🕒 {{ $counts['waiting'] ?? 0 }} waiting</span>
                <span>👷 {{ $counts['mohmd'] ?? 0 }} with Mohmd</span>
                @if ($counts['check'] ?? 0)<span>👀 {{ $counts['check'] }} to check</span>@endif
                @if ($counts['you'] ?? 0)<span>❗ {{ $counts['you'] }} need you</span>@endif
            </p>
            <ul class="seo-week-list">
                @foreach ($seoWeek as $row)
                    @php($job = $row['job'])
                    @php($change = $row['change'])
                    <li>
                        <span class="seo-week-state" title="{{ $row['label'] }}">{{ $row['icon'] }}</span>
                        <a href="#job-{{ $job->id }}" class="seo-week-title">{{ \Illuminate\Support\Str::after($job->title, 'SEO: ') }}</a>
                        <span class="muted seo-week-label">{{ $row['label'] }}@if($row['state'] === 'mohmd' && $job->handed_at) since {{ $job->handed_at->timezone('Asia/Bahrain')->format('D j M') }}@endif</span>
                        <span class="seo-week-links">
                            @php($page = $change?->wp_link ?: $job->page)
                            @if ($page && preg_match('~^https?://~i', $page))<a href="{{ $page }}" target="_blank" rel="noopener">page</a>@endif
                            @if ($change?->before_shot)<a href="{{ route('website.shot', [$change, 'before']) }}" target="_blank" rel="noopener">before</a>@endif
                            @if ($change?->after_shot)<a href="{{ route('website.shot', [$change, 'after']) }}" target="_blank" rel="noopener">after</a>@endif
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @unless ($connected)
        <div class="flash" role="status">The website is not connected yet, so the IT Manager cannot change it. @can('owner')Connect it in <a href="{{ route('settings') }}#website">Settings</a>.@endcan</div>
    @endunless

    @if ($waiting->isNotEmpty())
        <h2 class="board-h">Waiting for a check <span class="muted">· {{ $waiting->count() }}</span></h2>
        <div class="list">
            @foreach ($waiting as $change)
                <div class="row wait" id="change-{{ $change->id }}">
                    <div style="display:flex;flex-wrap:wrap;gap:8px;justify-content:space-between">
                        <b>{{ \App\Models\WebChange::KINDS[$change->kind] ?? $change->kind }}@if($change->wp_title) · {{ $change->wp_title }}@endif</b>
                        <span class="chip w">{{ $change->why_approval }}</span>
                    </div>
                    {{-- In full and exactly as it will be saved (links and markup included), so the approver sees everything. --}}
                    @foreach ($describe($change) as $line)<div style="white-space:pre-wrap;overflow-wrap:anywhere;font-family:ui-monospace,monospace;font-size:12px">{{ $line }}</div>@endforeach
                    @include('website._shots')
                    <div class="meta"><span>For request #{{ $change->web_job_id }}: {{ $change->job->title }}</span>@if($change->wp_link && preg_match('~^https?://~i', $change->wp_link))<a href="{{ $change->wp_link }}" target="_blank" rel="noopener">Open the page</a>@endif</div>
                    @if ($mayApprove)
                        <div class="inline-form">
                            <form method="POST" action="{{ route('website.approve', $change) }}">@csrf<button class="btn sm" type="submit">Approve: make it live</button></form>
                            <form method="POST" action="{{ route('website.reject', $change) }}" class="inline-form" style="flex:1">@csrf
                                <input class="field" name="reason" placeholder="Why not (goes to the IT Manager)" required maxlength="2000">
                                <button class="btn ghost sm" type="submit">Don't approve</button>
                            </form>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif


    @foreach ($sections as $key => $jobs)
        @if ($jobs->isNotEmpty())
            <h2 class="board-h">{{ $titles[$key] }} <span class="muted">· {{ $jobs->count() }}</span></h2>
            <div class="list">
                @foreach ($jobs as $job)
                    <div class="row {{ in_array($key, ['owner', 'refused'], true) ? 'wait' : ($key === 'done' ? 'done' : '') }}" id="job-{{ $job->id }}">
                        <div style="display:flex;flex-wrap:wrap;gap:8px;justify-content:space-between">
                            <b>#{{ $job->id }} {{ $job->title }}</b>
                            <span class="chip {{ in_array($key, ['owner', 'refused'], true) ? 'w' : '' }}">{{ \App\Models\WebJob::STATUSES[$job->status] ?? $job->status }}</span>
                        </div>
                        <div class="muted" style="white-space:pre-wrap">{{ $job->details }}</div>
                        <div class="meta">
                            <span>Asked by {{ $asker($job) }} · {{ $job->created_at->diffForHumans() }}</span>
                            @if ($job->page && preg_match('~^https?://~i', $job->page))<a href="{{ $job->page }}" target="_blank" rel="noopener">The page</a>@endif
                            @if ($job->refusals)<span>Refused {{ $job->refusals }} time(s)</span>@endif
                        </div>
                        @if ($job->it_reason && in_array($job->status, ['refused', 'owner'], true))
                            <div><b>{{ $job->status === 'owner' && $job->refusals < \App\Models\WebJob::MAX_REFUSALS ? 'The IT Manager asks you' : 'The IT Manager\'s reason' }}:</b> {{ $job->it_reason }}</div>
                        @endif
                        @if ($job->status === 'mohmd')
                            <div><b>For Mohmd, what to do:</b> <span style="white-space:pre-wrap">{{ $job->it_reason }}</span></div>
                            @if ($mayApprove)
                                <form method="POST" action="{{ route('website.finished', $job) }}" class="inline-form">@csrf
                                    <input class="field" name="note" placeholder="What you did (optional)" maxlength="2000">
                                    <button class="btn sm" type="submit">Done</button>
                                </form>
                            @endif
                        @endif
                        @if ($job->result)<div><b>Done:</b> <span style="white-space:pre-wrap">{{ $job->result }}</span></div>@endif

                        @if ($job->changes->isNotEmpty())
                            <details>
                                <summary>Changes · {{ $job->changes->count() }}</summary>
                                <div class="list">
                                    @foreach ($job->changes as $change)
                                        <div class="meta" style="display:grid;gap:4px">
                                            <span><b>{{ \App\Models\WebChange::KINDS[$change->kind] ?? $change->kind }}</b>@if($change->wp_title) · {{ $change->wp_title }}@endif · {{ \App\Models\WebChange::STATES[$change->status] ?? $change->status }}@if($change->applied_at) · {{ $change->applied_at->diffForHumans() }}@endif @if($change->wp_link && preg_match('~^https?://~i', $change->wp_link))· <a href="{{ $change->wp_link }}" target="_blank" rel="noopener">open</a>@endif</span>
                                            @foreach ($describe($change) as $line)<span class="muted" style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $line }}</span>@endforeach
                                            @include('website._shots')
                                            @if ($change->error)<span class="muted">{{ $change->error }}</span>@endif
                                            @if ($change->reject_reason)<span class="muted">Why not approved: {{ $change->reject_reason }}</span>@endif
                                            @if ($mayApprove && $change->canUndo())
                                                <form method="POST" action="{{ route('website.undo', $change) }}">@csrf<button class="btn ghost sm" type="submit" onclick="return confirm('Put this back as it was?')">Put back</button></form>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        @endif

                        @php($thread = $talk[$job->channel()] ?? collect())
                        <details @if(in_array($key, ['owner', 'refused', 'new'], true)) open @endif>
                            <summary>Discussion · {{ $thread->count() }}</summary>
                            <div class="list">
                                @foreach ($thread as $message)
                                    <div class="meta" style="display:grid;gap:2px">
                                        <b>{{ $message->agent ? $team->label($message->agent) : ($message->user?->name ?? 'Office') }}</b>
                                        <span style="white-space:pre-wrap">{{ $message->body }}</span>
                                    </div>
                                @endforeach
                                @if ($job->status === 'new')<div class="muted"><span class="dots" aria-hidden="true"><i></i><i></i><i></i></span> The IT Manager is on it…</div>@endif
                            </div>
                            @if (auth()->user()->isOwner() || $mayApprove || $job->user_id === auth()->id())
                                <form method="POST" action="{{ route('website.reply', $job) }}" class="inline-form">@csrf
                                    <input class="field" name="body" placeholder="Write to the IT Manager" required maxlength="4000">
                                    <button class="btn ghost sm" type="submit">Send</button>
                                </form>
                            @endif
                        </details>

                        @if ($job->status === 'refused' && ($job->user_id === auth()->id() || auth()->user()->isOwner()) && $job->agent === null)
                            <form method="POST" action="{{ route('website.change', $job) }}" class="panel">@csrf
                                <b>Change your request</b>
                                <textarea class="field" name="details" rows="3" required maxlength="4000">{{ $job->details }}</textarea>
                                <div class="inline-form"><button class="btn sm" type="submit">Send the changed request</button></div>
                            </form>
                        @endif
                        @if (in_array($job->status, ['refused', 'owner'], true) && ($job->user_id === auth()->id() || auth()->user()->isOwner()))
                            <form method="POST" action="{{ route('website.drop', $job) }}">@csrf<button class="btn ghost sm" type="submit">Drop the request</button></form>
                        @endif
                        @can('owner')
                            @if (in_array($job->status, ['refused', 'owner'], true))
                                <form method="POST" action="{{ route('website.overrule', $job) }}" class="inline-form">@csrf
                                    <input class="field" name="note" placeholder="{{ $job->status === 'owner' ? 'Your decision, e.g. Yes, use 25 BD' : 'Do it anyway, because…' }}" required maxlength="2000">
                                    <button class="btn sm" type="submit">{{ $job->status === 'owner' ? 'Decide' : 'Overrule: do it' }}</button>
                                </form>
                            @endif
                        @endcan
                    </div>
                @endforeach
            </div>
        @endif
    @endforeach

    <details class="ask-web" @if($errors->has('title') || $errors->has('details')) open @endif>
        <summary class="btn ghost">Ask the IT Manager for website work</summary>
        <form class="panel" method="POST" action="{{ route('website.store') }}" style="max-width:720px">
            @csrf
            <input class="field" name="title" placeholder="In a short line, e.g. Fix the airport price text on the Limousine page" required maxlength="200" value="{{ old('title') }}">
            <textarea class="field" name="details" rows="3" placeholder="Exactly what to change, and why" required maxlength="4000">{{ old('details') }}</textarea>
            <input class="field" name="page" type="url" placeholder="The page address (optional)" maxlength="500" value="{{ old('page') }}">
            <button class="btn" type="submit">Send to the IT Manager</button>
        </form>
    </details>
@endsection
