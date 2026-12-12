@extends('layouts.app', ['title' => 'Connect Claude · '.config('office.company.office_name')])

@section('content')
    <form method="POST" action="{{ route('mcp.authorize.decide') }}" class="panel login-box">
        @csrf
        @foreach ($fields as $field => $value)
            @if (is_string($value))
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endif
        @endforeach
        <div class="brand">Connect Claude?</div>
        <p style="margin:0"><b>{{ $client->name }}</b> wants to work in {{ config('office.company.office_name') }} as <b>{{ auth()->user()->name }}</b>.</p>
        <p class="muted" style="margin:0">It will be able to read the chats, questions, IT board, website work, facts and reports you can read, write in the chats, and answer the agents' questions. It cannot approve website changes, decide IT requests, or change settings and users.</p>
        <p class="muted" style="margin:0">After you allow it, you go back to <b>{{ $returnTo }}</b>. You can disconnect it any time in Settings.</p>
        <p class="muted" style="margin:0">Press Allow only if you just added the connector in Claude yourself. If someone sent you this link, press Cancel.</p>
        <div style="display:flex;gap:8px">
            <button class="btn" type="submit" name="decision" value="allow">Allow</button>
            <button class="btn ghost" type="submit" name="decision" value="deny">Cancel</button>
        </div>
    </form>
@endsection
