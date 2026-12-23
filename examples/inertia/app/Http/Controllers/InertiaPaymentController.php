<?php

namespace App\Http\Controllers;

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Facades\EPay;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class InertiaPaymentController
{
    public function show(Request $request, Order $order)
    {
        abort_unless((string) $order->user_id === (string) $request->user()->getKey(), 403);

        return Inertia::render('PayOrder', [
            'order' => ['id' => $order->id, 'number' => $order->number, 'total' => Money::paisa($order->total_paisa)->toDecimalString(), 'paid' => $order->paid_at !== null],
            'methods' => EPay::available(Money::paisa($order->total_paisa)),
            'form' => $request->session()->get('payment_form'),
        ]);
    }

    public function pay(Request $request, Order $order)
    {
        abort_unless((string) $order->user_id === (string) $request->user()->getKey(), 403);
        abort_if($order->paid_at !== null, 409, 'This order is already paid.');

        $amount = Money::paisa($order->total_paisa);
        $method = $request->validate(['method' => ['required', Rule::in(array_column(EPay::available($amount), 'key'))]])['method'];

        try {
            $redirect = EPay::checkout(new PaymentRequest(
                amount: $amount,
                reference: EPay::newReference($method),
                description: "Order {$order->number}",
            ), $method, $order);
        } catch (EPayException|ConnectionException $e) {
            report($e);

            return back()->withErrors(['method' => 'The payment could not be started. Try again or choose another method.']);
        }

        // Inertia requests cannot follow a redirect to another site, so the browser is sent there instead.
        return $redirect->isPost()
            ? back()->with('payment_form', ['url' => $redirect->url, 'fields' => $redirect->fields])
            : Inertia::location($redirect->fullUrl());
    }
}
