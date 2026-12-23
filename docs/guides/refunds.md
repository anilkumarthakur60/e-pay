# Refund guide

```php
$result = EPay::refund('ORDER-1', Money::rupees(50), 'Customer cancelled');
```

Pass `null` amount for a full remaining refund. If a refund's outcome is unclear (a dropped connection, a server error or an unreadable answer), it is stored as `unknown` and further refunds for that payment are blocked, because the money may already have moved. Check the provider's dashboard, then record what happened:

```php
EPay::resolveRefund($refund->id, succeeded: true, providerReference: 'RFND-1');
```

The package never retries a refund request by itself. It locks the transaction, rejects over-refunds, records the refund, updates the running total and fires `RefundProcessed` or `RefundFailed`.
