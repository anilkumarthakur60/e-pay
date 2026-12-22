# Refund guide

```php
$result = EPay::refund('ORDER-1', Money::rupees(50), 'Customer cancelled');
```

Pass `null` amount for a full remaining refund. The package locks the transaction, rejects over-refunds, records the refund, updates the running total and fires `RefundProcessed` or `RefundFailed`.
