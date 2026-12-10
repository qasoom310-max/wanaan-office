@extends('layouts.app', ['title' => 'Library · '.config('office.company.office_name')])

@section('content')
    <div class="desk-h">
        <div>
            <h1>Library</h1>
            <p class="muted lead">Everything kept for reference. What needs you is on My desk; this is where to look things up.</p>
        </div>
    </div>
    <div class="library">
        <a class="panel lib-card" href="{{ route('facts') }}"><b>Facts</b><span class="muted">What you confirmed. Every agent reads these before it answers.</span></a>
        <a class="panel lib-card" href="{{ route('questions') }}"><b>Questions</b><span class="muted">What the managers asked you, and your answers.</span></a>
        <a class="panel lib-card" href="{{ route('reports') }}"><b>Monthly reports</b><span class="muted">Each manager's report on the month, written on the 1st.</span></a>
        <a class="panel lib-card" href="{{ route('ideas') }}"><b>IT board</b><span class="muted">Every build the team asked for: waiting, approved, being built, done.</span></a>
        <a class="panel lib-card" href="{{ route('plan') }}"><b>Website plan</b><span class="muted">The new booking website, page by page.</span></a>
        <a class="panel lib-card" href="{{ route('office.3d') }}"><b>3D office</b><span class="muted">The same office as a room.</span></a>
    </div>
@endsection
