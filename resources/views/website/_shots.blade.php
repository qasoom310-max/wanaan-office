{{-- The page before and after one change, side by side; tap a picture to see the whole page. --}}
@if ($change->before_shot || $change->after_shot || $change->shot_note)
    <div class="shots">
        @foreach (['before' => 'Before', 'after' => 'After'] as $which => $label)
            @php($path = $which === 'before' ? $change->before_shot : $change->after_shot)
            <figure>
                <figcaption>{{ $label }}</figcaption>
                @if ($path)
                    <a href="{{ route('website.shot', [$change, $which]) }}" target="_blank" rel="noopener" title="Open the whole page">
                        <img src="{{ route('website.shot', [$change, $which]) }}" alt="The page {{ strtolower($label) }} the change" loading="lazy">
                    </a>
                @else
                    <div class="shot-empty">{{ $which === 'after' && in_array($change->status, ['waiting', 'applying'], true) ? 'Taken when it goes live' : ($which === 'after' && $change->status === 'applied' && ! $change->shot_note ? 'Being taken…' : 'No picture') }}</div>
                @endif
            </figure>
        @endforeach
    </div>
    @if ($change->shot_note)<span class="muted">{{ $change->shot_note }}</span>@endif
@endif
