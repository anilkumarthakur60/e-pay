<?php

namespace App\Listeners;

use Anil\EPay\Events\PaymentSucceeded;
use App\Models\Order;

/** The only place an order becomes paid. The browser returning to your site proves nothing. */
class MarkOrderPaid
{
    public function handle(PaymentSucceeded $event): void
    {
        $order = $event->transaction->payable;

        if ($order instanceof Order) {
            // Changes nothing if the order is already paid, so running twice is harmless.
            Order::whereKey($order->getKey())->whereNull('paid_at')->update(['paid_at' => now()]);
        }
    }
}
