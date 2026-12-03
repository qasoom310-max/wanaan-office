<nav class="subtabs" aria-label="Setup">
    <a href="{{ route('settings') }}" @if(request()->routeIs('settings')) aria-current="page" @endif>Settings</a>
    <a href="{{ route('users') }}" @if(request()->routeIs('users')) aria-current="page" @endif>Users</a>
</nav>
