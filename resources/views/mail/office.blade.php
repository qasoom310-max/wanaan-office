<!doctype html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f4f6f8;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#16202b">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #dde3e8;border-radius:10px;padding:22px">
        <div style="font-size:12px;color:#5b6876;margin-bottom:6px">{{ config('office.company.office_name') }}</div>
        <h1 style="font-size:18px;margin:0 0 14px">{{ $title }}</h1>
        @foreach ($lines as $line)
            <p style="margin:0 0 10px;line-height:1.5">{{ $line }}</p>
        @endforeach
        @if ($items !== [])
            <ul style="margin:0 0 14px;padding-inline-start:18px;line-height:1.5">
                @foreach ($items as $item)
                    <li style="margin-bottom:6px;white-space:pre-line">{{ $item }}</li>
                @endforeach
            </ul>
        @endif
        @if ($button && $link)
            <a href="{{ $link }}" style="display:inline-block;background:#0f7b74;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:6px;font-weight:600">{{ $button }}</a>
        @endif
    </div>
</body>
</html>
