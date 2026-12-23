<?php

namespace App\Http\Controllers;

use Anil\EPay\DTO\Customer;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Facades\EPay;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class OrderPaymentController
{
    public function show(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);

        return view('orders.show', [
            'order' => $order,
            'payments' => $order->payments()->latest()->get(),
            'methods' => EPay::available(Money::paisa($order->total_paisa)),
        ]);
    }

    /** Used for the first attempt and for every retry: each attempt gets its own reference. */
    public function pay(Request $request, Order $order)
    {
        $this->authorizeOwner($request, $order);
        abort_if($order->paid_at !== null, 409, 'This order is already paid.');

        $amount = Money::paisa($order->total_paisa);
        $driver = $request->validate([
            'driver' => ['required', Rule::in(array_column(EPay::available($amount), 'key'))],
        ])['driver'];

        return EPay::checkout(new PaymentRequest(
            amount: $amount,
            reference: EPay::newReference($driver),
            description: "Order {$order->number}",
            customer: new Customer($request->user()->name, $request->user()->email),
        ), $driver, $order);
    }

    public function refund(Request $request, Order $order)
    {
        Gate::authorize('refund-orders');
        $rupees = $request->validate(['rupees' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2']])['rupees'] ?? null;

        $payment = $order->payments()
            ->whereIn('status', [PaymentStatus::Completed, PaymentStatus::PartiallyRefunded])
            ->firstOrFail();

        // No amount refunds everything that is left.
        $result = EPay::refund($payment->reference, $rupees === null ? null : Money::rupees((string) $rupees), 'Requested by staff');

        return back()->with('status', $result->success ? 'Refunded.' : 'Refund failed: '.$result->message);
    }

    private function authorizeOwner(Request $request, Order $order): void
    {
        abort_unless((string) $order->user_id === (string) $request->user()->getKey(), 403);
    }
}
