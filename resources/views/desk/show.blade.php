@extends('layouts.app', ['title' => 'My desk · '.config('office.company.office_name')])

@section('content')
    @php
        $approvals = $ideas->count() + $pages->count() + $webJobs->count();
        $parts = array_filter([
            $questions->count() ? $questions->count().' '.\Illuminate\Support\Str::plural('question', $questions->count()) : null,
            $approvals ? $approvals.' '.\Illuminate\Support\Str::plural('approval', $approvals) : null,
        ]);
    @endphp
    <div class="desk-h">
        <div>
            <h1>My desk</h1>
            <p class="muted lead">Only you can open this page. What needs you, the week's report, and the managers room.</p>
        </div>
        <p class="desk-status {{ $parts ? 'busy' : '' }}" role="status">
            @if ($parts)
                <b>{{ implode(' · ', $parts) }}</b> waiting for you
            @else
                Nothing needs you right now.
            @endif
        </p>
    </div>

    @if ($lastTick === null || $lastTick->lt(now()->subMinutes(45)))
        <div class="err" role="alert"><b>The office timer has stopped</b> (last ran {{ $lastTick?->diffForHumans() ?? 'never' }}). It starts again by itself while the office is open; if this stays red, tell IT.</div>
    @endif

    <div class="desk-grid">
        <div class="desk-main">
            {{-- 1. The week --}}
            <section class="panel" id="report">
                <div class="row-h">
                    <h2>This week's report</h2>
                    @if ($report)<span class="muted small">Thursday {{ \Illuminate\Support\Carbon::parse($report['date'])->format('j M') }} · written by {{ $team->displayName('sec') }}</span>@endif
                </div>
                @if ($report)
                    <div class="report-body">{!! \Illuminate\Support\Str::markdown($report['message']->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                @else
                    <p class="muted">The first report comes on Thursday afternoon. The Secretary writes it from what the managers did in their room this week, and it is emailed to you too.</p>
                @endif
            </section>

            {{-- 2. Questions only the owner can answer --}}
            <section class="panel" id="questions">
                <div class="row-h"><h2>Questions from the managers</h2><a class="small" href="{{ route('questions') }}">Answered ones</a></div>
                @forelse ($questions as $question)
                    <div class="row q">
                        <b>{{ $question->question }}</b>
                        @if ($question->why)<div class="muted">{{ $question->why }}</div>@endif
                        <div class="meta"><span class="chip w">{{ $team->label($question->agent) }}</span></div>
                        @include('questions._answer')
                    </div>
                @empty
                    <p class="muted">No questions. Managers add them when only you can answer.</p>
                @endforelse
            </section>

            {{-- 3. Approvals --}}
            <section class="panel" id="approvals">
                <h2>Waiting for your approval</h2>
                @if ($approvals === 0)
                    <p class="muted">Nothing to approve.</p>
                @endif
                @foreach ($ideas as $idea)
                    <div class="row wait">
                        <div class="row-h"><b>{{ $idea->title }}</b><span class="chip w">IT build</span></div>
                        <div class="muted">{{ $idea->why }}</div>
                        <div class="meta"><span>Asked by {{ $team->exists($idea->agent) ? $team->label($idea->agent) : $idea->agent }}</span><span>Size: {{ $idea->size }}</span>@if($idea->status === 'rethink')<span>Sent back to rethink</span>@endif</div>
                        <div class="inline-form">
                            <form method="POST" action="{{ route('ideas.decide', $idea) }}">@csrf<input type="hidden" name="status" value="yes"><button class="btn" type="submit">Approve</button></form>
                            @if ($idea->status === 'wait')
                                <form method="POST" action="{{ route('ideas.decide', $idea) }}">@csrf<input type="hidden" name="status" value="later"><button class="btn ghost" type="submit">Not now</button></form>
                            @endif
                            <a class="btn ghost" href="{{ route('ideas') }}#idea-{{ $idea->id }}">Discuss or send back</a>
                        </div>
                    </div>
                @endforeach
                @foreach ($pages as $page)
                    <div class="row wait">
                        <div class="row-h"><b>{{ $page->title }}</b><span class="chip w">Website page plan</span></div>
                        <div class="muted">{{ $page->purpose }}</div>
                        <div class="inline-form">
                            <form method="POST" action="{{ route('plan.decide', $page) }}">@csrf<input type="hidden" name="decision" value="approve"><button class="btn" type="submit">Approve</button></form>
                            <a class="btn ghost" href="{{ route('plan') }}#page-{{ $page->id }}">Read it or ask for changes</a>
                        </div>
                    </div>
                @endforeach
                @foreach ($webJobs as $job)
                    <div class="row wait">
                        <div class="row-h"><b>{{ $job->title }}</b><span class="chip w">Website job</span></div>
                        @if ($job->it_reason)<div class="muted">{{ \Illuminate\Support\Str::limit($job->it_reason, 240) }}</div>@endif
                        <div class="inline-form"><a class="btn ghost" href="{{ route('website') }}#job-{{ $job->id }}">Decide on Website work</a></div>
                    </div>
                @endforeach
            </section>

            {{-- 4. The managers room --}}
            <section class="chat room" id="room" data-channel="managers">
                <div class="chat-h">
                    <b>Managers room</b>
                    <span class="tag">Only you can read it · the managers work here on their routines</span>
                    <span class="tools"><span class="count" data-count></span><button class="btn ghost sm" type="button" data-big>Bigger</button></span>
                </div>
                <div class="msgs-wrap"><div class="msgs" data-msgs aria-live="polite"></div><button type="button" class="jump" data-jump hidden>↓ New messages</button></div>
                @include('office._compose', ['placeholder' => 'Hold a meeting: every manager reads it and answers… (@Name to ask just one)'])
            </section>
        </div>

        <aside class="desk-side">
            <section class="panel" id="numbers">
                <div class="row-h"><h2>Today's numbers</h2>@if ($scorecard)<span class="muted small">{{ $scorecard->day->format('D j M') }}</span>@endif</div>
                @if ($scorecard)
                    <ul class="plain">
                        @foreach (\App\Office\Scorecard\ScorecardMaker::METRICS as $metric => $meaning)
                            @if ($scorecard->value($metric) !== null)
                                <li title="{{ $meaning }}"><b>{{ str_contains($meaning, 'BHD') ? number_format($scorecard->value($metric), 0).' BHD' : number_format($scorecard->value($metric)) }}</b> · {{ \Illuminate\Support\Str::after($meaning, ': ') }} <span class="muted">({{ \Illuminate\Support\Str::before($meaning, ':') }})</span></li>
                            @endif
                        @endforeach
                    </ul>
                    @if ($scorecard->problems)
                        <p class="muted small">Not read yet today (asked again every half hour until late morning): {{ implode('; ', $scorecard->problems) }}</p>
                    @endif
                    <p class="muted small">Read from the ERP every morning at 5, by code. Agents quote these numbers, they do not type their own.</p>
                @else
                    <p class="muted small">The first numbers come tomorrow morning at 5, read from the ERP.</p>
                @endif
            </section>

            <section class="panel">
                <h2>Coming up</h2>
                <ul class="plain">
                    @foreach (array_slice($coming, 0, 7) as $item)
                        <li><b>{{ $item['next']->format('D j M, g a') }}</b> · {{ $item['title'] }} <span class="muted">({{ $team->displayName($item['agent']) }})</span></li>
                    @endforeach
                    <li><b>1st of the month</b> · Every manager's monthly report</li>
                </ul>
                <p class="muted small">These start by themselves. The work shows in the managers room.</p>
            </section>

            @php
                $month = $spending->thisMonth();
                $budget = $spending->budget();
                $used = $spending->used();
                $level = $used === null ? 'none' : ($used >= 1 ? 'over' : ($used >= config('office.budget_warning') ? 'near' : 'ok'));
            @endphp
            <section class="panel spend-panel spend-{{ $level }}">
                <h2>AI spending</h2>
                <p><b>${{ number_format($month, 2) }}</b> this month @if($budget) of ${{ number_format($budget, 2) }}@endif · today ${{ number_format($spending->today(), 2) }}</p>
                @if ($budget)
                    <span class="spend-bar" aria-hidden="true"><span style="width:{{ min(100, round(($used ?? 0) * 100)) }}%"></span></span>
                    <p class="muted small">
                        @if ($level === 'over') Budget used up: employees have stopped; managers use the reserve only for what can't wait.
                        @elseif ($level === 'near') Nearly used ({{ round($used * 100) }}%): agents keep answers short.
                        @else ${{ number_format($budget - $month, 2) }} left. Raise it when the work brings results.
                        @endif
                    </p>
                @else
                    <p class="muted small">No monthly budget set.</p>
                @endif
                <a class="btn ghost sm" href="{{ route('settings') }}#budget">{{ $budget ? 'Change budget' : 'Set a budget' }}</a>
            </section>

            <section class="panel">
                <div class="row-h"><h2>Monthly reports</h2><a class="small" href="{{ route('reports') }}">All</a></div>
                @forelse ($monthly as $monthlyReport)
                    <a class="side-link" href="{{ route('reports.show', $monthlyReport) }}">{{ $monthlyReport->title }} <span class="muted">· {{ $team->exists($monthlyReport->agent) ? $team->displayName($monthlyReport->agent) : $monthlyReport->agent }}</span></a>
                @empty
                    <p class="muted small">Written on the 1st of each month.</p>
                @endforelse
            </section>
        </aside>
    </div>

    <script type="application/json" id="office-data">{!! json_encode($officeData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endsection
