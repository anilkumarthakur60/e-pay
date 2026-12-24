# Refund guide

```php
$result = EPay::refund('ORDER-1', Money::rupees(50), 'Customer cancelled');
```

The currency must be the one the customer paid in. Pass `null` amount for a full remaining refund. If a refund's outcome is unclear (a dropped connection, a server error or an unreadable answer), it is stored as `unknown` and further refunds for that payment are blocked, because the money may already have moved. Check the provider's dashboard, then record what happened:

```php
EPay::resolveRefund($refund->id, succeeded: true, providerReference: 'RFND-1');
```

## Voids

A void cancels a whole payment before the provider settles it, so the customer is not charged. Cybersource cards and [Himalayan Bank](../providers/himalayan-bank.md) support it, usually on the same day.

```php
if (! EPay::void('ORDER-1', 'Wrong item')->success) {
    EPay::refund('ORDER-1', reason: 'Wrong item');   // too late to void
}
```

It is recorded like a full refund: the payment becomes `refunded`, `RefundProcessed` fires, and the history shows `void`. An unclear outcome blocks further refunds in the same way. From the command line: `php artisan epay:refund ORDER-1 --void`.

## Refunds made at the provider

When a status check or webhook reports a full refund, or a void of a paid card payment, the package records it and fires `RefundProcessed`. Completed payments are not checked again automatically; `php artisan epay:status {reference}` asks the provider.

Providers do not report the amount of a partial refund. The payment becomes `partially_refunded` with `meta['refund_amount_unknown']`, and `EPay::refund()` is blocked until you enter the amount with `EPay::recordManualRefund()`.

The package never retries a refund request by itself. It locks the transaction, rejects over-refunds, records the refund, updates the running total and fires `RefundProcessed` or `RefundFailed`.
