# Webhook guide

The package mounts `POST /epay/webhook/{driver}`. Signed webhooks are trusted once their signature is checked.

## Unsigned webhooks

A driver that cannot check signatures (NPI or NepalPay QR without `nchl_public_cert`) is accepted only from the addresses in `EPAY_WEBHOOK_IPS`, a comma-separated list of IPv4 or IPv6 addresses and ranges:

```env
EPAY_WEBHOOK_IPS=203.0.113.0/24,2001:db8::/32
```

An unsigned message is only a hint: the package still asks the provider before changing the payment. The list never excuses a signature that fails. Behind a load balancer, configure Laravel's trusted proxies so the real address is seen.

## Storage, repeats and replay

Every accepted webhook is stored in `epay_webhooks` before it is processed. A repeat of a handled webhook gets the same answer; a repeat of a failed one is processed again. To process stored webhooks yourself:

```bash
php artisan epay:webhook-replay --failed
php artisan epay:webhook-replay 01JH...
```

Signatures and credentials needed for a replay are stored encrypted with your `APP_KEY`.

## Queue

Set `EPAY_WEBHOOK_QUEUE` to process webhooks on that queue. NepalPay QR is always answered directly, because the bank reads the result in the response.

Set `EPAY_WEBHOOK_RATE_LIMIT=300,1` or your provider's required limit.
