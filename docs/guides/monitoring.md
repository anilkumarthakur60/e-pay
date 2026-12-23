# Monitoring

## Events

| Event | When | Useful fields |
|---|---|---|
| `ProviderError` | A provider could not be reached or answered with an error | `driver`, `operation`, `httpStatus`, `isOutage`, `reference` |
| `CallbackRejected` | A callback or webhook was refused and changed nothing | `driver`, `source`, `reason` (`signature`, `amount`, `other`), `reference`, `ip` |
| `PaymentUnresolved` | Automatic checks ended without an answer | `transaction` |

`isOutage` is true when the provider is unreachable, failing, limiting you or rejecting your credentials. It is false when it refused one request.

```php
Event::listen(function (ProviderError $event) {
    if ($event->isOutage) {
        Log::channel('slack')->error("{$event->driver}: {$event->message}");
    }
});
```

A few rejected callbacks are normal. Many from one address can mean someone is forging them.

## Report

```bash
php artisan epay:report                      # last 30 days
php artisan epay:report --days=1 --mode=live --json
```

Shows payments, success rate, open payments and their age, payments to review, amounts and the most common failures for each provider. Success is paid out of finished payments; open ones are not counted.

## Hide a failing provider

Set `EPAY_HIDE_AFTER_FAILURES=5` to leave a provider out of `EPay::available()` for 10 minutes after 5 outages in a row within 5 minutes. It is off by default, needs a cache shared by your servers, and never hides the last remaining method. Payments already started continue as usual. Change the times under `health` in `config/epay.php`.
