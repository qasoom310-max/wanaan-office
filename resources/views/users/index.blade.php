@extends('layouts.app', ['title' => 'Users · Wanaan Office'])

@section('content')
    <form class="panel" method="POST" action="{{ route('users.store') }}" style="max-width:560px">
        @csrf
        <b>Add a person</b>
        <p class="muted" style="margin:0"><b>Staff</b> can talk to the agents (the Everyone chat and their own private chats) and read the Facts, Questions, IT board, Website plan and reports. Only an <b>owner</b> confirms facts, answers questions, approves IT requests and the website plan, and opens Settings and Users. Agents know when they are talking to staff, not to you.</p>
        <input class="field" name="name" value="{{ old('name') }}" placeholder="Name" aria-label="Name" required maxlength="80">
        <input class="field" type="email" name="email" value="{{ old('email') }}" placeholder="Email (they sign in with it)" aria-label="Email" required>
        <select class="field" name="role" aria-label="Role">
            <option value="staff" @selected(old('role', 'staff') === 'staff')>Staff</option>
            <option value="owner" @selected(old('role') === 'owner')>Owner</option>
        </select>
        <button class="btn" type="submit">Add and show a one-time password</button>
    </form>

    <div class="panel" style="max-width:760px">
        <b>People</b>
        <div class="list">
            @foreach ($users as $user)
                <div class="meta" style="justify-content:space-between;flex-wrap:wrap;gap:8px;{{ $user->isDisabled() ? 'opacity:.55' : '' }}">
                    <span>
                        <b>{{ $user->name }}</b> <span class="muted">{{ $user->email }}</span>
                        · {{ $user->isOwner() ? 'Owner' : 'Staff' }}
                        @if ($user->approves_website && ! $user->isOwner()) · approves website changes @endif
                        @if ($user->isDisabled()) · <b>turned off</b>@endif
                        @if ($user->must_change_password && ! $user->isDisabled()) · <span class="muted">has not chosen a password yet</span>@endif
                        @if ($user->is(auth()->user())) · <span class="muted">you</span>@endif
                    </span>
                    @unless ($user->is(auth()->user()))
                        <span style="display:flex;gap:6px;flex-wrap:wrap">
                            <form method="POST" action="{{ route('users.role', $user) }}">@csrf
                                <input type="hidden" name="role" value="{{ $user->isOwner() ? 'staff' : 'owner' }}">
                                <button class="btn ghost sm" type="submit" onclick="return confirm('{{ $user->isOwner() ? 'Make '.e($user->name).' staff?' : 'Make '.e($user->name).' an owner? Owners can change everything.' }}')">{{ $user->isOwner() ? 'Make staff' : 'Make owner' }}</button>
                            </form>
                            @unless ($user->isOwner())
                                <form method="POST" action="{{ route('users.website', $user) }}">@csrf
                                    <button class="btn ghost sm" type="submit">{{ $user->approves_website ? 'Stop approving website changes' : 'Approves website changes' }}</button>
                                </form>
                            @endunless
                            <form method="POST" action="{{ route('users.reset', $user) }}">@csrf
                                <button class="btn ghost sm" type="submit" onclick="return confirm('Give {{ e($user->name) }} a new one-time password?')">New password</button>
                            </form>
                            <form method="POST" action="{{ route('users.toggle', $user) }}">@csrf
                                <button class="btn ghost sm" type="submit" onclick="return confirm('{{ $user->isDisabled() ? 'Let '.e($user->name).' sign in again?' : 'Turn off '.e($user->name).'? They are signed out and cannot sign in. Their messages stay.' }}')">{{ $user->isDisabled() ? 'Turn on' : 'Turn off' }}</button>
                            </form>
                        </span>
                    @endunless
                </div>
            @endforeach
        </div>
    </div>
@endsection
