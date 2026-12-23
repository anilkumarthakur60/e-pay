# Payment links

Collect one payment by sending a customer an address:

```php
$link = EPay::paymentLink(
    Money::rupees(1500),
    'Invoice 7',
    payable: $invoice,                // optional, available later as $transaction->payable
    expiresAt: now()->addWeek(),      // optional
);

$link->url();       // send this
$link->wasPaid();
$link->cancel();    // stops new payments
```

The customer sees the amount, chooses a method and pays. The amount comes from the link, so it cannot be changed. After a failure the same link can be tried again; after a payment it closes, and a refund does not open it again.

Listen for `PaymentSucceeded` as usual. If a customer manages to pay twice, `DuplicatePayment` fires for the later payment. Anyone with the address can open it, so do not put private details in the description.

Publish the page to restyle it with `php artisan vendor:publish --tag=epay-views` (`pay.blade.php`).
