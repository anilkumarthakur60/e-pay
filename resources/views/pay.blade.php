<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('epay::messages.payment') }}</title>
</head>
<body>
<main>
    <h1>{{ $link->description ?: __('epay::messages.payment') }}</h1>
    <p>{{ __('epay::messages.amount') }}: {{ $link->currency }} {{ $link->money()->toDecimalString() }}</p>
    @error('payment_method')
        <p role="alert">{{ $message }}</p>
    @enderror
    @if($paid)
        <p role="status">{{ __('epay::messages.link_paid') }}</p>
    @elseif($methods === [])
        <p role="status">{{ __('epay::messages.link_closed') }}</p>
    @else
        <form method="post" action="{{ $link->url() }}">
            @csrf
            @include('epay::payment-methods', ['methods' => $methods])
            <button>{{ __('epay::messages.continue') }}</button>
        </form>
    @endif
</main>
</body>
</html>
