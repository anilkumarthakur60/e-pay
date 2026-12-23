<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('epay::messages.redirecting') }}</title>
    <style>
        body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f6f7f9;color:#1f2937;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
        .box{text-align:center;padding:32px}
        .spin{width:36px;height:36px;border:4px solid #d1d5db;border-top-color:#2563eb;border-radius:50%;animation:s 1s linear infinite;margin:0 auto 16px}
        @keyframes s{to{transform:rotate(360deg)}}
        button{margin-top:16px;padding:10px 18px;border:0;border-radius:6px;background:#2563eb;color:#fff;font-size:15px;cursor:pointer}
    </style>
</head>
<body>
<div class="box">
    <div class="spin"></div>
    <p>{{ __('epay::messages.redirecting') }}</p>
    @if($redirect->isPost())
        <form id="epay-form" method="POST" action="{{ $redirect->url }}">
            @foreach($redirect->fields as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <noscript><button type="submit">{{ __('epay::messages.continue') }}</button></noscript>
        </form>
        <script>document.getElementById('epay-form').submit();</script>
    @else
        <a href="{{ $redirect->fullUrl() }}"><button type="button">{{ __('epay::messages.continue') }}</button></a>
        <script>window.location.replace(@json($redirect->fullUrl()));</script>
    @endif
</div>
</body>
</html>
