<input class="field" name="title" maxlength="150" required placeholder="e.g. Limousine: 20,000 BHD a month" value="{{ old('title', $goal?->title) }}" aria-label="Goal name">
<select class="field" name="metric" aria-label="The number it follows" required>
    @foreach ($metrics as $key => $meaning)
        <option value="{{ $key }}" @selected(old('metric', $goal?->metric) === $key)>{{ $meaning }}</option>
    @endforeach
</select>
<input class="field" type="number" name="target" min="0.001" step="any" required placeholder="Monthly target, e.g. 20000" value="{{ old('target', $goal ? (float) $goal->target : null) }}" aria-label="Monthly target">
<select class="field" name="agent" aria-label="The manager who owns it" required>
    @foreach ($managers as $key => $label)
        <option value="{{ $key }}" @selected(old('agent', $goal?->agent) === $key)>{{ $label }}</option>
    @endforeach
</select>
