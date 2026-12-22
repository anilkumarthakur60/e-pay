# Retry guide

Use `epay:recheck` for a safety-net scan. Pending, ambiguous and not-found transactions keep rechecking until terminal or exhausted. The recheck backoff is configured in `epay.recheck.backoff_minutes`.

```php
$schedule->command('epay:recheck')->everyFiveMinutes();
```

Run queue workers and use `EPay::confirm($reference, context: ['force_refresh' => true])` only when a provider refresh is explicitly required.
