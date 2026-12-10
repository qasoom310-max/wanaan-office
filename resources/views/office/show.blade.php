@extends('layouts.app', ['title' => config('office.company.office_name')])

@section('content')
    @can('owner')
        @php $unnamed = collect(array_keys($team->all()))->filter(fn ($agent) => $team->nameOf($agent) === null); @endphp
        @if ($unnamed->isNotEmpty())
            <details class="panel" @if($errors->has('name')) open @endif>
                <summary><b>Name your team</b> <span class="muted">· {{ $unnamed->count() }} still unnamed. A name is set once and stays for good.</span></summary>
                @foreach ($unnamed as $unnamedAgent)
                    <form class="nrow name-form" method="POST" action="{{ route('names.store') }}">
                        @csrf
                        <input type="hidden" name="agent" value="{{ $unnamedAgent }}">
                        <label class="nrole" for="name-{{ $unnamedAgent }}">{{ $team->title($unnamedAgent) }}</label>
                        <input class="field" id="name-{{ $unnamedAgent }}" name="name" maxlength="20" placeholder="e.g. Noura" autocomplete="off" required>
                        <button class="btn ghost" type="submit">Lock name</button>
                    </form>
                @endforeach
            </details>
        @endif
    @endcan

    <div class="office-h">
        <p class="muted lead">Each team works on its own routine and talks to the others. <b>Employees ask their manager; only managers bring things to the owner.</b></p>
        <a class="btn ghost sm" href="{{ route('office.3d') }}">3D view</a>
    </div>

    <div class="now" id="now" aria-live="polite"><span class="now-l">Right now</span><span>Nobody is working.</span></div>

    @php $paused = collect(array_keys($team->all()))->filter(fn ($a) => $team->isPaused($a)); @endphp
    <div class="org">
        @foreach ($team->byTeam() as $teamKey => $agents)
            @php
                $working = collect($agents)->reject(fn ($a) => $team->isPaused($a))->sortByDesc(fn ($a) => $team->isManager($a))->values();
            @endphp
            @continue($working->isEmpty())
            <section class="team">
                <h2>{{ config('office.teams.'.$teamKey) }}</h2>
                <div class="desks">
                    @foreach ($working as $deskAgent)
                        @php $profile = $team->get($deskAgent); $lead = $team->isManager($deskAgent); @endphp
                        <a class="desk {{ $lead ? 'lead' : ($team->managerOf($deskAgent) ? 'member' : '') }}" data-desk="{{ $deskAgent }}" href="{{ route('office', ['with' => $deskAgent]) }}#chats" title="Talk to {{ $team->displayName($deskAgent) }} alone">
                            @if (($openQuestions[$deskAgent] ?? 0) > 0)
                                <span class="badge" title="Questions waiting for the owner">{{ $openQuestions[$deskAgent] }} ?</span>
                            @endif
                            <span class="name">{{ $team->displayName($deskAgent) }} @if($lead)<span class="chip mgr">Manager</span>@endif</span>
                            <span class="role">@if($team->nameOf($deskAgent))<b>{{ $profile['title'] }}</b> · @endif{{ $profile['role'] }}</span>
                            <span class="tags">
                                @forelse ($team->connectedSources($deskAgent) as $source)
                                    <span class="tag data" title="{{ ['erp' => 'Reads the ERP: '.implode(', ', array_map(fn (string $section): string => $section === 'calendar' ? 'the ad calendar (may add selling windows and edit the ones it added)' : $section, $profile['erp'] ?? [])), 'seo' => 'Reads the SEO system', 'web' => 'Searches the web', 'office' => 'Reads the office: questions, IT board, spending, team chat'][$source] ?? $source }}">{{ ['erp' => 'ERP', 'seo' => 'SEO', 'web' => 'Web', 'office' => 'Office'][$source] ?? $source }}</span>
                                @empty
                                    <span class="tag">Talk only</span>
                                @endforelse
                                @if (! $lead && ($boss = $team->managerOf($deskAgent)))
                                    <span class="tag">Reports to {{ $team->displayName($boss) }}</span>
                                @endif
                            </span>
                            <span class="state" data-state><span class="dot"></span><span data-step>Ready</span></span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
    @if ($paused->isNotEmpty())
        <p class="muted paused-line">Paused for now ({{ $paused->count() }}): {{ $paused->map(fn ($a) => $team->displayName($a))->implode(', ') }}. They keep their names and chats and start again when switched on @can('owner')in <a href="{{ route('settings') }}#agents">Settings</a>@endcan</p>
    @endif

    @can('boss')
        <a class="room-link" href="{{ route('desk') }}#room"><b>Managers room</b> <span class="muted">· where the managers work together and you hold meetings · only you can read it</span> <span aria-hidden="true">→</span></a>
    @endcan

    <div class="chats" id="chats">
        <section class="chat" data-channel="everyone">
            <div class="chat-h">
                <b>Everyone</b>
                <span class="tag">Team meeting · everyone reads, answers or argues · @Name asks one</span>
                @php $meeting = $spending->averageMeeting(); $seats = count($team->active()); @endphp
                <span class="tag" title="Every agent at work takes a turn, so a meeting message costs about {{ $seats }} replies">{{ $meeting !== null ? 'A meeting costs about $'.number_format($meeting, 2) : 'A meeting is about '.$seats.' replies' }}</span>
                <span class="tools"><span class="count" data-count></span><button class="btn ghost sm" type="button" data-big>Bigger</button></span>
            </div>
            <div class="msgs-wrap"><div class="msgs" data-msgs aria-live="polite"></div><button type="button" class="jump" data-jump hidden>↓ New messages</button></div>
            @include('office._compose', ['placeholder' => 'Give the team an instruction… everyone reads it (@Name to ask just one)'])
        </section>

        <section class="chat" data-channel="{{ $privateChannel }}" data-private-chat>
            <div class="chat-h">
                <b>Private chat with <span data-private-name>{{ $team->label($agent) }}</span></b>
                <span class="tag">Only you · kept forever</span>
                <span class="tools"><span class="count" data-count></span><button class="btn ghost sm" type="button" data-big>Bigger</button></span>
            </div>
            <div class="picker" role="radiogroup" aria-label="Who to talk to alone">
                @foreach (array_keys($team->all()) as $key)
                    {{-- A paused agent shows only when there is history to read. --}}
                    @continue($team->isPaused($key) && $pickerCounts[$key] === 0 && $key !== $agent)
                    <button type="button" role="radio" class="pick" data-pick="{{ $key }}"
                            data-channel-for="{{ $key === 'sec' ? 'secretary' : 'direct:'.$key }}"
                            data-label="{{ $team->label($key) }}" data-name="{{ $team->displayName($key) }}"
                            aria-checked="{{ $key === $agent ? 'true' : 'false' }}">
                        {{ $team->displayName($key) }}@if($team->isPaused($key)) <small>(paused)</small>@endif @if($pickerCounts[$key] > 0)<span class="pick-n">{{ $pickerCounts[$key] }}</span>@endif
                    </button>
                @endforeach
            </div>
            <div class="msgs-wrap"><div class="msgs" data-msgs aria-live="polite"></div><button type="button" class="jump" data-jump hidden>↓ New messages</button></div>
            @include('office._compose', ['placeholder' => 'Write to '.$team->displayName($agent).' alone…'])
        </section>
    </div>

    @php
        $officeData = ['history' => $history, 'reads' => $reads, 'historyUrl' => route('office.history'), 'stateUrl' => route('office.state'), 'chatUrl' => route('office.chat'), 'mentions' => $team->mentionable()];
    @endphp
    <script type="application/json" id="office-data">{!! json_encode($officeData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endsection
