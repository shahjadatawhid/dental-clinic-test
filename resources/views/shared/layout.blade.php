<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') · {{ setting('clinic.name') }}</title>
    {{-- Public page for a patient's phone: self-contained, no app scripts. --}}
    <style>
        * { box-sizing: border-box; }
        body { font-family: "Segoe UI", "Noto Sans Bengali", Arial, sans-serif; color: #111; margin: 0; background: #f4f4f5; font-size: 15px; line-height: 1.45; }
        .page { max-width: 640px; margin: 0 auto; background: #fff; padding: 20px 16px 32px; min-height: 100vh; }
        .clinic { border-bottom: 2px solid #111; padding-bottom: 10px; margin-bottom: 14px; }
        .clinic h1 { margin: 0; font-size: 20px; }
        .muted { color: #555; font-size: 13px; }
        ol { padding-left: 22px; margin: 8px 0 0; }
        li { margin-bottom: 12px; }
        .box { border: 1px solid #ddd; border-radius: 8px; padding: 10px 12px; margin-top: 14px; }
        .notice { text-align: center; padding: 48px 8px; }
        .notice h2 { margin: 0 0 8px; }
        .actions { margin-top: 20px; }
        .actions button { padding: 10px 16px; font-size: 15px; cursor: pointer; }
        @media print { body { background: #fff; } .actions { display: none; } .page { min-height: 0; } }
    </style>
</head>
<body>
    <div class="page">
        <div class="clinic">
            <h1>{{ setting('clinic.name') }}</h1>
            @if (setting('clinic.phone'))
                <div class="muted">{{ __('Phone') }}: {{ setting('clinic.phone') }}</div>
            @endif
        </div>
        @yield('content')
    </div>
</body>
</html>
