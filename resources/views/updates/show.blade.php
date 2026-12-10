@extends('layouts.app', ['title' => $entry->title." · What's new · ".config('office.company.office_name')])

@section('content')
    <div data-updates-page="{{ $entry->key === $latest ? $latest : '' }}">
        <a class="upd-back" href="{{ route('updates') }}">← What's new</a>
    </div>

    <article class="upd" style="max-width:900px">
        <div class="upd-h">
            <h1>{{ $entry->title }}</h1>
            <span class="chip">{{ $entry->areaLabel() }}</span>
        </div>
        <div class="meta"><span>{{ $entry->date->format('j M Y') }}</span></div>

        <h3>In short</h3>
        <ul>
            @foreach ($entry->points as $point)
                <li>{{ $point }}</li>
            @endforeach
        </ul>

        @if ($entry->details !== [])
            <h3>The full explanation</h3>
            @foreach ($entry->details as $paragraph)
                <p>{{ $paragraph }}</p>
            @endforeach
        @endif

        @if ($entry->images !== [])
            <h3>Pictures</h3>
            <div class="upd-pics">
                @foreach ($entry->images as $image)
                    <div class="upd-pic">
                        <div class="upd-pair">
                            @foreach (['before' => 'Before', 'after' => 'After'] as $side => $label)
                                @if ($image[$side])
                                    @php($src = route('updates.image', [$entry->key, $image[$side]]))
                                    <figure>
                                        <figcaption>{{ $label }}</figcaption>
                                        <a href="{{ $src }}" target="_blank" rel="noopener"><img src="{{ $src }}" alt="{{ $label }}: {{ $image['caption'] }}" loading="lazy"></a>
                                    </figure>
                                @endif
                            @endforeach
                        </div>
                        <div class="muted">{{ $image['caption'] }}</div>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($entry->guide !== [])
            <h3>How to use it</h3>
            <ol>
                @foreach ($entry->guide as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        @endif
    </article>
@endsection
