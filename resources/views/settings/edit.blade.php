@extends('layouts.app', ['title' => 'Settings · '.config('office.company.office_name')])

@section('content')
    @include('settings._tabs')
    <div class="panel" id="timer" style="max-width:720px">
        <b>Office timer</b>
        <p class="muted" style="margin:0">The routines, monthly reports, emails and retries start from a timer every 10 minutes. Last ran: <b>{{ $lastTick ? \Illuminate\Support\Carbon::parse($lastTick)->diffForHumans() : 'never' }}</b>.</p>
        <p class="muted" style="margin:0">In Hostinger: hPanel → Advanced → Cron Jobs → Custom. Set it to run every 10 minutes, paste this line as the command, and save.</p>
        <code style="display:block;overflow-wrap:anywhere;background:var(--sunk);padding:8px;border-radius:6px;font-size:12px">{{ $cronLine }}</code>
        <button class="btn ghost sm" type="button" data-copy="{{ $cronLine }}" style="width:max-content">Copy the line</button>
    </div>

    <form class="panel" id="agents" method="POST" action="{{ route('settings.agents') }}" style="max-width:560px">
        @csrf @method('PUT')
        <b>Who is at work</b>
        <p class="muted" style="margin:0">Untick an agent to pause it: it keeps its name and chats, but takes no part in meetings, routines or questions, and costs nothing. Tick it again when its time comes.</p>
        <p class="muted" style="margin:0">Each agent also has its own AI model. Opus is the strongest and the dearest; Sonnet does most work as well at half the price; Haiku is for small jobs at a fraction (it cannot search the web, so agents who do keep Sonnet or Opus).</p>
        <div class="switches">
            @foreach ($team->byTeam() as $teamKey => $agents)
                @foreach ($agents as $switchAgent)
                    <div class="switch-row" style="justify-content:space-between;gap:8px;flex-wrap:wrap">
                        <label style="display:flex;gap:8px;align-items:center">
                            <input type="checkbox" name="on[]" value="{{ $switchAgent }}" @checked(! $team->isPaused($switchAgent)) @disabled($switchAgent === 'sec')>
                            <span><b>{{ $team->label($switchAgent) }}</b>@if ($team->isManager($switchAgent)) <span class="muted">· manager</span>@endif</span>
                        </label>
                        <select class="field" name="model[{{ $switchAgent }}]" aria-label="AI model of {{ $team->label($switchAgent) }}" style="width:auto">
                            @foreach (config('office.prices') as $modelId => $modelInfo)
                                @if (($modelInfo['web'] ?? false) || ! $team->searchesWeb($switchAgent))
                                    <option value="{{ $modelId }}" @selected($team->modelFor($switchAgent) === $modelId)>{{ $modelInfo['name'] ?? $modelId }}</option>
                                @endif
                            @endforeach
                        </select>
                    </div>
                @endforeach
            @endforeach
        </div>
        <button class="btn" type="submit">Save who is at work and their models</button>
    </form>

    <form class="panel" id="budget" method="POST" action="{{ route('settings.budget') }}" style="max-width:560px">
        @csrf @method('PUT')
        <b>Monthly AI budget</b>
        <p class="muted" style="margin:0">From 80% every agent keeps its answers short. At 100% employees stop; managers may go up to {{ round(config('office.manager_reserve') * 100) }}% over, only for what can't wait. At {{ 100 + round(config('office.manager_reserve') * 100) }}% everyone stops until you raise it. Messages are always saved. Set your Anthropic console limit at least this high: ${{ $spending->ceiling() !== null ? number_format($spending->ceiling(), 2) : '…' }}. These figures are estimates at list prices; the exact bill is in the Anthropic console.</p>
        <p style="margin:0">This month so far: <b>${{ number_format($spending->thisMonth(), 2) }}</b>@if($spending->budget()) of ${{ number_format($spending->budget(), 2) }}@endif · today ${{ number_format($spending->today(), 2) }}</p>
        <div class="inline-form">
            <input class="field" type="number" name="budget" min="1" max="100000" step="1" value="{{ $spending->budget() }}" placeholder="e.g. 50" aria-label="Monthly budget in US dollars" required>
            <button class="btn" type="submit">Save budget</button>
        </div>
        @php $byAgent = $spending->byAgentThisMonth(); @endphp
        @if ($byAgent !== [])
            <div class="list" style="margin-top:4px">
                @foreach ($byAgent as $agent => $cost)
                    <div class="meta" style="justify-content:space-between"><span>{{ $team->exists($agent) ? $team->label($agent) : $agent }}</span><b>${{ number_format($cost, 2) }}</b></div>
                @endforeach
            </div>
        @endif
    </form>

    <form class="panel" method="POST" action="{{ route('settings.update') }}" style="max-width:560px">
        @csrf @method('PUT')
        <b>AI key</b>
        @if ($connected)
            <p class="muted" style="margin:0">Connected{{ $keyEnding ? ' with a key ending in …'.$keyEnding : ' (from the server settings)' }}. Paste a new key to replace it.</p>
        @else
            <p class="muted" style="margin:0">Not connected: the agents can't think yet. Create a key at console.anthropic.com → API keys, and paste it here. It is stored encrypted and never shown again.</p>
        @endif
        <input class="field" type="password" name="anthropic_api_key" placeholder="sk-ant-…" autocomplete="off" required>
        <button class="btn" type="submit">Save key</button>
    </form>

    <form class="panel" id="erp" method="POST" action="{{ route('settings.erp') }}" style="max-width:560px">
        @csrf @method('PUT')
        <b>Company data (ERP)</b>
        @if ($erpConnected)
            <p class="muted" style="margin:0">Connected to <b>{{ $erpUrl }}</b>, companies {{ $erpWorkspaces }}. Read-only: the ERP itself refuses anything but reading, except the two things the owner can switch on there (Rent Car Fares SEO drafts, and the Marketing Manager adding selling windows to the ad calendar). Connect again below to switch to another ERP or key.</p>
        @else
            <p class="muted" style="margin:0">Not connected. Agents that need company data stay "Talk only" until it is.</p>
        @endif
        <p class="muted" style="margin:0">In the ERP, sign in as the owner, open <b>Settings → AI office</b>, press <b>Create key</b> and copy it. Paste it here.</p>
        <input class="field" type="url" name="erp_url" value="{{ old('erp_url', $erpUrl ?: 'https://erp.wanaan-bh.com') }}" placeholder="https://erp.wanaan-bh.com" aria-label="ERP address" required>
        <input class="field" type="password" name="erp_key" placeholder="office_…" autocomplete="off" aria-label="ERP office key" required>
        <button class="btn" type="submit">Connect the ERP</button>
    </form>

    <form class="panel" id="website" method="POST" action="{{ route('settings.website') }}" style="max-width:560px">
        @csrf @method('PUT')
        <b>Website (WordPress)</b>
        @if ($wpConnected)
            <p class="muted" style="margin:0">Connected to <b>{{ $wpUrl }}</b> as <b>{{ $wpUser }}</b>. The IT Manager works on it from the Website work page. Connect again below to change the user or password.</p>
        @else
            <p class="muted" style="margin:0">Not connected. The IT Manager cannot touch the website until it is.</p>
        @endif
        <ol class="muted" style="margin:0;padding-inline-start:18px">
            <li><a href="{{ route('website.plugin') }}">Download the plugin</a>, then in WordPress: Plugins → Add New → Upload plugin → choose the file → Install → Activate. To update it later, do the same and choose <b>Replace current with uploaded</b>.</li>
            <li>Users → Add New: a user only for the IT Manager (for example "office-it"), role <b>Shop manager</b>. Never an administrator.</li>
            <li>Open that user → Application passwords → name it "{{ config('office.company.office_name') }}" → Add. Copy the password it shows.</li>
            <li>Paste the user name and that password here.</li>
        </ol>
        <input class="field" type="url" name="wp_url" value="{{ old('wp_url', $wpUrl ?: config('office.company.website_url')) }}" aria-label="Website address" required>
        <input class="field" type="text" name="wp_user" value="{{ old('wp_user', $wpUser) }}" placeholder="office-it" aria-label="WordPress user name" autocomplete="off" required>
        <input class="field" type="password" name="wp_password" placeholder="xxxx xxxx xxxx xxxx xxxx xxxx" aria-label="Application password" autocomplete="off" required>
        <button class="btn" type="submit">Connect the website</button>
    </form>

    <form method="POST" action="{{ route('settings.pictures') }}" class="panel" style="max-width:560px" id="pictures">
        @csrf
        @method('PUT')
        <b>Website pictures</b>
        @if ($picturesReady)
            <p class="muted" style="margin:0">On. The IT Manager takes a picture of the page before and after every change (shown on the Website work page), and can look at any page of the site to check it. Save a new key below to replace it.</p>
        @else
            <p class="muted" style="margin:0">Off. Pictures are taken by Google PageSpeed, which needs a free key: Google Cloud Console → APIs &amp; Services → enable "PageSpeed Insights API" → Credentials → Create credentials → API key. Paste it here.</p>
        @endif
        <input class="field" type="password" name="pagespeed_key" placeholder="AIza…" aria-label="Google PageSpeed key" autocomplete="off" required>
        <button class="btn" type="submit">Save the picture key</button>
    </form>

    <div class="panel" style="max-width:560px">
        <b>SEO system</b>
        @if ($seoConnected)
            <p class="muted" style="margin:0">Connected to {{ $seoUrl }}. Read-only. The marketing team follows its keywords and writing calendar.</p>
        @else
            <p class="muted" style="margin:0">Not connected. The marketing team stays "Talk only" until it is (php artisan office:connect-seo).</p>
        @endif
    </div>

    <div class="panel" id="claude" style="max-width:560px">
        <b>Claude connector</b>
        <p class="muted" style="margin:0">Work with the office from Claude. In claude.ai: Settings → Connectors → Add custom connector, paste this address, then sign in here as an owner and press Allow. In Claude Code: <code>claude mcp add --transport http office {{ $mcpUrl }}</code>.</p>
        <code style="display:block;overflow-wrap:anywhere;background:var(--sunk);padding:8px;border-radius:6px;font-size:12px">{{ $mcpUrl }}</code>
        <button class="btn ghost sm" type="button" data-copy="{{ $mcpUrl }}" style="width:max-content">Copy the address</button>
        @if ($claudeConnections->isEmpty())
            <p class="muted" style="margin:0">Nothing is connected yet.</p>
        @else
            <div class="list">
                @foreach ($claudeConnections as $connection)
                    <form method="POST" action="{{ route('mcp.connections.destroy', $connection) }}" class="meta" style="justify-content:space-between" onsubmit="return confirm('Disconnect this Claude?')">
                        @csrf @method('DELETE')
                        <span>{{ $connection->client?->name ?? 'Claude' }} · {{ $connection->user?->name }} · last used {{ $connection->last_used_at?->diffForHumans() ?? 'not yet' }}</span>
                        <button class="btn ghost sm" type="submit">Disconnect</button>
                    </form>
                @endforeach
            </div>
        @endif
    </div>
@endsection
