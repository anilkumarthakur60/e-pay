# Webhook guide

Mount the package route or add signature verification to an application route. Signed provider webhooks are authoritative; unsigned allowlisting is only appropriate for providers that do not support signatures.

```php
Route::post('/hooks/epay/{driver}', WebhookController::class);
```

Set `EPAY_WEBHOOK_RATE_LIMIT=300,1` or your provider's required limit.
