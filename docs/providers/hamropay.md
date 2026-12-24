# Hamro Pay

Driver key: `hamropay` · Class: `Anil\EPay\Drivers\Wallet\HamroPayDriver`

> ⚠ **Unconfirmed.** Hamro Pay publishes no documentation. This driver follows a community package, [sarojsardar/HamroPay](https://github.com/sarojsardar/HamroPay). Its test hosts and the live API host answered in December 2026, but nobody has tried the driver with a merchant account. Live mode stays blocked until you set `allow_live`.

## Settings

| Env | What it is |
|---|---|
| `HAMROPAY_MERCHANT_ID` | Merchant ID |
| `HAMROPAY_CLIENT_ID` | Client ID |
| `HAMROPAY_CLIENT_API_KEY` | Client API key |
| `HAMROPAY_SECRET_KEY` | Secret for signing requests |
| `HAMROPAY_WEBHOOK_SECRET` | Secret for checking notifications; without it the webhook is off |
| `HAMROPAY_GATEWAY_URL` | Live checkout address. It is not public, so ask Hamro Pay |

## How it works

1. The package opens a session (`/v1/checkout/sessionId`) and posts the customer to the checkout page.
2. The customer's return only says which payment to ask about.
3. The package asks `/v1/checkout/transaction` for the status and compares the amount.

Amounts are in paisa. A payment can be Rs 10 to Rs 50,000. Signatures are base64 HMAC-SHA512 of the values joined by commas.

| Hamro Pay | Package |
|---|---|
| `SUCCESS`, `COMPLETED` | `completed` |
| `PENDING`, `NOT_INITIATED` | `pending` |
| `FAILED` | `failed` |
| Anything else | `ambiguous` |

There is no refund API.
