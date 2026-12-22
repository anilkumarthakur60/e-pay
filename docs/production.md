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
- Add alerting for `PaymentPending`, `PaymentFailed`, `RefundFailed`, and unresolved rechecks.
- Test cancel, decline, timeout, repeated callback, webhook and refund flows in sandbox.
