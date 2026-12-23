# Configuration

`php artisan epay:install` publishes `config/epay.php`. Most settings come from `.env`. Each [provider page](provider-support.md) lists its own keys.

## General

| `.env` | Default | Purpose |
|---|---|---|
| `EPAY_DEFAULT` | `esewa` | Provider used when you name none |
| `EPAY_MODE` | `sandbox` | `sandbox` or `live`. A provider can override it, for example `KHALTI_MODE` |
| `EPAY_SUCCESS_URL`, `EPAY_FAILURE_URL` | none | Where the customer goes after returning |
| `EPAY_PERSIST` | `true` | Store payments. Without it there are no rechecks, refund records or payment links |
| `EPAY_DB_CONNECTION` | app default | Database connection for the tables |

If your orders use UUID or ULID keys, set `persistence.payable_key_type` before you migrate.

## Routes

| `.env` | Default | Purpose |
|---|---|---|
| `EPAY_ROUTES` | `true` | Register the package's routes |
| `EPAY_ROUTE_PREFIX` | `epay` | First part of their address |
| `EPAY_RATE_LIMIT` | `60,1` | Requests per minutes for customer pages |
| `EPAY_WEBHOOK_RATE_LIMIT` | `300,1` | The same for webhooks |

| Route | Purpose |
|---|---|
| `/epay/callback/{driver}` | The customer returns from the provider |
| `/epay/cancel/{driver}` | The customer cancelled |
| `/epay/webhook/{driver}` | Messages from the provider's server |
| `/epay/pay/{code}` | [Payment links](guides/payment-links.md) |

## Background work

| `.env` | Default | Purpose |
|---|---|---|
| `EPAY_RECHECK_QUEUE` | `default` | Queue for [rechecks](guides/retries.md) |
| `EPAY_WEBHOOK_QUEUE` | none | Process webhooks on this queue instead of at once |
| `EPAY_WEBHOOK_IPS` | none | Addresses allowed to send [unsigned webhooks](guides/webhooks.md#unsigned-webhooks) |
| `EPAY_HIDE_AFTER_FAILURES` | `0` (off) | [Hide a failing provider](guides/monitoring.md#hide-a-failing-provider) |

## Privacy and logs

| `.env` | Default | Purpose |
|---|---|---|
| `EPAY_RETENTION_DAYS` | `365` | Age at which `epay:prune` clears payloads and customer details |
| `EPAY_ENCRYPT_CUSTOMER_PAYLOADS` | `false` | Encrypt them in the database |
| `EPAY_LOG_CHANNEL` | app default | Log channel |
| `EPAY_LOG_BODIES` | `false` | Also log request and response bodies, with secrets removed |

## Per provider

Add any of these to a provider in `config/epay.php`:

```php
'esewa' => [
    // ...
    'label' => 'eSewa wallet',
    'logo' => '/images/esewa.svg',
    'min_amount_paisa' => 1000,
    'max_amount_paisa' => 10000000,
    'allow_live' => true, // use an unconfirmed provider in live mode, after certifying it
],
```

A provider can appear more than once under different names, each with its own keys. Every bank card gateway is one `cybersource` entry.

## Pages and language

The package's pages are in English and Nepali and follow your application's locale.

```bash
php artisan vendor:publish --tag=epay-views
php artisan vendor:publish --tag=epay-lang
```
