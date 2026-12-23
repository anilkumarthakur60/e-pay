# Events

All events are in `Anil\EPay\Events`.

| Event | When |
|---|---|
| `PaymentInitiated` | A payment was started |
| `PaymentSucceeded` | The provider confirmed the payment |
| `PaymentPending` | The provider has no final answer yet |
| `PaymentFailed` | The payment failed or expired |
| `PaymentCancelled` | The customer cancelled |
| `PaymentUnresolved` | [Automatic checks ended](../guides/retries.md#when-the-checks-run-out) without an answer |
| `DuplicatePayment` | The same order was [paid twice](../guides/retries.md#paying-twice) |
| `RefundProcessed` | A refund went through, including one made in the provider's dashboard |
| `RefundFailed` | The provider declined a refund |
| `ProviderError` | A provider [could not be reached or answered with an error](../guides/monitoring.md#events) |
| `CallbackRejected` | A callback or webhook [was refused](../guides/monitoring.md#events) |
| `QrStatusChanged` | A QR payment changed. It can be broadcast to the browser |

Payment events carry `result` and `transaction`. Refund events carry a refund `result` and `transaction`. `transaction` is null when you turn storage off.

```php
$event->transaction->payable;             // your order
$event->transaction->reference;
$event->result->providerReference;
$event->result->amount?->toDecimalString();
```

Each event fires once per change. `DuplicatePayment` can fire for both payments if they finish at the same moment.
