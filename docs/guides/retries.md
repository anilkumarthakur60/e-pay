# Retry guide

Use `epay:recheck` for a safety-net scan. Pending, ambiguous and not-found transactions keep rechecking until terminal or exhausted. The recheck backoff is configured in `epay.recheck.backoff_minutes`.

```php
$schedule->command('epay:recheck')->everyFiveMinutes();
```

Run queue workers and use `EPay::confirm($reference, context: ['force_refresh' => true])` only when a provider refresh is explicitly required.

## When the checks run out

The payment stays `ambiguous`, `PaymentUnresolved` fires once, and automatic checks stop. List these payments with `Transaction::needsReview()`; `epay:recheck` also counts them. To ask the provider again, name the payment:

```bash
php artisan epay:recheck ORDER-1
```

## Paying twice

Use a new reference for each attempt and pass the same order to `EPay::checkout()`. If two attempts succeed, both are kept and `DuplicatePayment` fires for the later one so you can refund it. If both finish at the same moment, it can fire for each, so check the order before refunding.
