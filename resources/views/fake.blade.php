<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('epay::messages.fake_title') }}</title>
    <style>
        body{font-family:system-ui,sans-serif;background:#f6f7f9;color:#1f2937;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
        .card{background:#fff;border-radius:12px;padding:32px;box-shadow:0 4px 24px rgba(0,0,0,.08);max-width:420px;width:100%}
        h1{font-size:18px;margin:0 0 8px}.muted{color:#6b7280;font-size:14px}
        .amt{font-size:32px;font-weight:700;margin:16px 0}
        form{display:flex;gap:8px;margin-top:16px}
        button{flex:1;padding:12px;border:0;border-radius:8px;color:#fff;font-size:15px;cursor:pointer}
        .ok{background:#16a34a}.no{background:#dc2626}.cancel{background:#6b7280}
    </style>
</head>
<body>
<div class="card">
    <h1>{{ __('epay::messages.fake_title') }}</h1>
    <div class="muted">{{ __('epay::messages.reference') }}: {{ $reference }}</div>
    <div class="amt">NPR {{ number_format($amount / 100, 2) }}</div>
    <form method="POST" action="{{ $action }}">
        @csrf
        <button class="ok" name="outcome" value="completed">{{ __('epay::messages.approve') }}</button>
        <button class="no" name="outcome" value="failed">{{ __('epay::messages.decline') }}</button>
        <button class="cancel" name="outcome" value="cancelled">{{ __('epay::messages.cancel') }}</button>
    </form>
    <p class="muted" style="margin-top:16px">{{ __('epay::messages.fake_note') }}</p>
</div>
</body>
</html>
