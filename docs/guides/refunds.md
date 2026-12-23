# Refund guide

```php
$result = EPay::refund('ORDER-1', Money::rupees(50), 'Customer cancelled');
```

Pass `null` amount for a full remaining refund. If a refund's outcome is unclear (a dropped connection, a server error or an unreadable answer), it is stored as `unknown` and further refunds for that payment are blocked, because the money may already have moved. Check the provider's dashboard, then record what happened:

```php
EPay::resolveRefund($refund->id, succeeded: true, providerReference: 'RFND-1');
```

## Refunds made at the provider

When a status check or webhook reports a full refund, the package records it and fires `RefundProcessed`. Completed payments are not checked again automatically; `php artisan epay:status {reference}` asks the provider.

Providers do not report the amount of a partial refund. The payment becomes `partially_refunded` with `meta['refund_amount_unknown']`, and `EPay::refund()` is blocked until you enter the amount with `EPay::recordManualRefund()`.

The package never retries a refund request by itself. It locks the transaction, rejects over-refunds, records the refund, updates the running total and fires `RefundProcessed` or `RefundFailed`.
