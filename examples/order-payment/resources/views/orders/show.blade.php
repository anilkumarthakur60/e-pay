<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Order {{ $order->number }}</title>
</head>
<body>
    <h1>Order {{ $order->number }}</h1>
    <p>Total: Rs {{ \Anil\EPay\DTO\Money::paisa($order->total_paisa)->toDecimalString() }}</p>

    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif

    @if ($order->paid_at)
        <p>Paid on {{ $order->paid_at->toDayDateTimeString() }}</p>
    @else
        <form method="post" action="{{ route('orders.pay', $order) }}">
            @csrf
            <label for="driver">Pay with</label>
            <select id="driver" name="driver">
                @foreach ($methods as $method)
                    <option value="{{ $method['key'] }}">{{ $method['label'] }}</option>
                @endforeach
            </select>
            @error('driver')
                <p role="alert">{{ $message }}</p>
            @enderror
            <button>Pay</button>
        </form>
    @endif

    @can('refund-orders')
        <form method="post" action="{{ route('orders.refund', $order) }}">
            @csrf
            <label for="rupees">Refund in rupees (empty for the rest)</label>
            <input id="rupees" name="rupees" inputmode="decimal">
            <button>Refund</button>
        </form>
    @endcan

    <h2>Attempts</h2>
    <ul>
        @forelse ($payments as $payment)
            <li>{{ $payment->reference }}: {{ $payment->status->label() }}</li>
        @empty
            <li>None yet</li>
        @endforelse
    </ul>
</body>
</html>
