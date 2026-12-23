# Production checklist

Before live mode:

- Run migrations and keep database backups.
- Run queue workers for rechecks and webhooks.
- Run Laravel's scheduler for `epay:recheck`.
- Serve the application over HTTPS.
- Configure provider callback, cancel and webhook URLs explicitly.
- Store private keys and secrets outside the repository and protect key-file permissions.
- Set `EPAY_MODE=live` only after provider onboarding.
- Set `allow_live=true` only for a provider that has been certified.
- Configure queue, cache and database monitoring.
- Add alerting for `PaymentUnresolved`, `DuplicatePayment`, `PaymentFailed`, `RefundFailed`, `ProviderError` and `CallbackRejected` (see [monitoring](guides/monitoring.md)).
- Test cancel, decline, timeout, repeated callback, webhook and refund flows in sandbox.
- Schedule `epay:prune` daily and set `EPAY_RETENTION_DAYS`. It clears stored payloads, webhook bodies and customer details, and keeps amounts, statuses and references.
- Set `EPAY_ENCRYPT_CUSTOMER_PAYLOADS=true` to encrypt customer details and payloads. Existing rows stay readable. Keep old keys in `APP_PREVIOUS_KEYS` when you rotate `APP_KEY`.
