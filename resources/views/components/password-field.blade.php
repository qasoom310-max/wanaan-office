@props(['name', 'label', 'autocomplete' => 'current-password', 'autofocus' => false])
{{-- A password box with an eye to show or hide what was typed. --}}
<label>{{ $label }}
    <span class="pw-field">
        <input class="field" type="password" name="{{ $name }}" required autocomplete="{{ $autocomplete }}" @if($autofocus) autofocus @endif>
        <button type="button" class="pw-eye" aria-label="Show password" aria-pressed="false" title="Show password"
                onclick="const i=this.previousElementSibling,s=i.type==='password';i.type=s?'text':'password';this.setAttribute('aria-pressed',s);this.setAttribute('aria-label',s?'Hide password':'Show password');this.title=this.getAttribute('aria-label');i.focus();">
            <svg class="pw-show" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
            <svg class="pw-hide" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.9 10.9 0 0 1 12 5c6.5 0 10 7 10 7a17.7 17.7 0 0 1-3.2 4.2M6.6 6.6A17.6 17.6 0 0 0 2 12s3.5 7 10 7a10.7 10.7 0 0 0 5.4-1.4"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
        </button>
    </span>
</label>
