<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    {{-- Self-contained styles: prints the same on any printer, A5/A4 portrait --}}
    <style>
        * { box-sizing: border-box; }
        body { font-family: "Segoe UI", Arial, sans-serif; color: #111; margin: 0; background: #f4f4f5; font-size: 13px; }
        .page { max-width: 760px; margin: 24px auto; background: #fff; padding: 32px; }
        .clinic { display: flex; justify-content: space-between; border-bottom: 2px solid #111; padding-bottom: 12px; margin-bottom: 16px; }
        .clinic h1 { margin: 0; font-size: 22px; }
        .muted { color: #555; }
        .doc-title { font-size: 18px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { padding: 6px 8px; border-bottom: 1px solid #ddd; text-align: left; vertical-align: top; }
        th { background: #f4f4f5; font-size: 12px; text-transform: uppercase; }
        .num { text-align: right; white-space: nowrap; }
        .totals { margin-left: auto; width: 280px; margin-top: 12px; }
        .totals td { border: 0; padding: 3px 8px; }
        .totals .grand td { font-size: 15px; font-weight: 700; border-top: 2px solid #111; }
        .meta { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 24px; margin: 8px 0; }
        .void { border: 3px solid #b91c1c; color: #b91c1c; font-weight: 700; padding: 8px; text-align: center; margin-bottom: 12px; font-size: 16px; }
        .sign { margin-top: 48px; display: flex; justify-content: space-between; }
        .sign div { border-top: 1px solid #111; padding-top: 4px; width: 200px; text-align: center; }
        .actions { max-width: 760px; margin: 16px auto 0; text-align: right; }
        .actions button { padding: 8px 16px; font-size: 14px; cursor: pointer; }
        @media print {
            body { background: #fff; }
            .page { margin: 0; padding: 0; max-width: none; }
            .actions { display: none; }
        }
    </style>
</head>
<body>
    <div class="actions">
        <button type="button" onclick="window.print()">{{ __('Print / Save as PDF') }}</button>
    </div>
    <div class="page">
        <div class="clinic">
            <div>
                <h1>{{ setting('clinic.name') }}</h1>
                @if (setting('clinic.address'))
                    <div class="muted" style="white-space: pre-line">{{ setting('clinic.address') }}</div>
                @endif
                <div class="muted">
                    @if (setting('clinic.phone')) {{ __('Phone') }}: {{ setting('clinic.phone') }} @endif
                    @if (setting('clinic.email')) · {{ setting('clinic.email') }} @endif
                </div>
                @if (setting('clinic.registration_no'))
                    <div class="muted">{{ __('Reg. no.') }} {{ setting('clinic.registration_no') }}</div>
                @endif
            </div>
            <div style="text-align: right">
                <div class="doc-title">@yield('doc-title')</div>
                @yield('doc-number')
            </div>
        </div>

        @yield('content')
    </div>
</body>
</html>
