<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ __('epay::messages.payment') }}</title></head>
<body>
<main>
    <h1>{{ __('epay::messages.payment') }}</h1>
    <p>{{ __('epay::messages.amount') }}: {{ $currency }} {{ $amount }}</p>
    @if($qrSvg)
        <div role="img" aria-label="{{ __('epay::messages.qr_code') }}">{!! $qrSvg !!}</div>
    @endif
    @if($expiresAt)
        <p>{{ __('epay::messages.expires') }}: <span id="countdown" data-expires="{{ $expiresAt->toIso8601String() }}"></span></p>
    @endif
</main>
<script>
const countdown = document.getElementById('countdown');
if (countdown) {
    const end = new Date(countdown.dataset.expires).getTime();
    setInterval(() => {
        const seconds = Math.max(0, Math.floor((end - Date.now()) / 1000));
        countdown.textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
    }, 1000);
}
const poll = async () => {
    const response = await fetch(@json($statusUrl), {headers: {'Accept': 'application/json'}});
    if (!response.ok) return;
    const data = await response.json();
    if (data.status === 'completed') {
        window.location.assign(@json($successUrl));
    } else if (['failed','cancelled','expired','refunded'].includes(data.status)) {
        window.location.assign(@json($failureUrl));
    }
};

if (window.Echo) {
    window.Echo.channel(@json($webSocketChannel)).listen('.QrStatusChanged', (event) => {
        const status = event.status;
        if (status === 'completed') {
            window.location.assign(@json($successUrl));
        } else if (['failed','cancelled','expired','refunded'].includes(status)) {
            window.location.assign(@json($failureUrl));
        }
    });
} else {
    setInterval(poll, 3000);
}
@if($socketUrl)
// The message is only a hint: the server asks the provider before anything changes.
try {
    new WebSocket(@json($socketUrl)).addEventListener('message', () => poll().catch(() => {}));
} catch (e) {}
@endif
</script>
</body>
</html>
