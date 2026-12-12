@extends('layouts.app', ['title' => 'Connect Claude · '.config('office.company.office_name')])

@section('content')
    <div class="panel login-box">
        <div class="brand">Claude can't connect</div>
        <p style="margin:0">{{ $reason }}</p>
    </div>
@endsection
