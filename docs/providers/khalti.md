# Khalti (ePayment KPG-2)

Driver key: `khalti` · Class: `Anil\EPay\Drivers\Wallet\KhaltiDriver` · Spec: `requirement.md §6.2`

Official documentation (verified 2026-10):

- https://docs.khalti.com/khalti-epayment/ — initiate, return URL, lookup, status codes, generic errors
- https://docs.khalti.com/api/refund/ — refund API
- https://docs.khalti.com/getting-started/ — sandbox signup, test credentials, sandbox amount cap
- https://docs.khalti.com/gotchas/ — FAQ (sandbox "Amount must be less than 200", fee range, iframe/CSP notes)

## Credentials

| Config key | Env | Notes |
|---|---|---|
| `secret_key` | `KHALTI_SECRET_KEY` | Sent as `Authorization: Key {secret_key}` |
| `public_key` | `KHALTI_PUBLIC_KEY` | Not used by the server flow; kept for the JS/mobile checkout |
| `website_url` | `KHALTI_WEBSITE_URL` | Defaults to `APP_URL` (mandatory field on initiate) |
| `return_url` | `KHALTI_RETURN_URL` | Optional; defaults to the package callback route |
| `mode` | `KHALTI_MODE` | `sandbox` or `live` |

## Sandbox access

1. Register a test merchant at `https://test-admin.khalti.com/#/join/merchant` (log in with OTP `987654`) and copy
   the **live secret key** shown on the test dashboard — sandbox keys are labelled "live" too. Production keys come
   from `https://admin.khalti.com/`.
2. Pay on the test checkout with test Khalti IDs `9800000000` … `9800000005`, MPIN `1111`, OTP `987654`.
3. E-banking and card payments are not available in the sandbox, and sandbox merchants cannot receive more than
   **NPR 200 per transaction** (`Amount must be less than 200.`). Live limits come from Khalti merchant support.

## Endpoints

| | Sandbox | Live |
|---|---|---|
| Initiate | `https://dev.khalti.com/api/v2/epayment/initiate/` | `https://khalti.com/api/v2/epayment/initiate/` |
| Lookup | `https://dev.khalti.com/api/v2/epayment/lookup/` | `https://khalti.com/api/v2/epayment/lookup/` |
| Refund | `https://dev.khalti.com/api/merchant-transaction/{transaction_id}/refund/` | `https://khalti.com/api/merchant-transaction/{transaction_id}/refund/` |

## Flow

1. `initiate()` POSTs `return_url`, `website_url`, `amount` (paisa), `purchase_order_id`, `purchase_order_name`,
   `customer_info`, optional `amount_breakdown[]` (from tax/service/delivery parts; must sum to `amount`),
   `product_details[]` (from items) and any `meta` keys starting with `merchant_` (echoed back by Khalti).
   Returns `PaymentRedirect::get(payment_url)` with `providerReference = pidx` and `expiresAt`
   (`expires_in` is 1800 s in the docs sample; production links expire after 60 minutes by default).
2. Khalti redirects (GET) to `return_url?pidx&status&transaction_id&tidx&amount&total_amount&mobile&purchase_order_id&purchase_order_name`
   (the sample also shows a `txnId`). It is unsigned; `handleCallback()` returns an unverified hint. Callback
   `status` values: `Completed`, `Pending`, `User canceled`.
3. `verify()` POSTs `lookup {pidx}`. Khalti: "Please use the lookup API for the final validation of the transaction."

## Lookup status values

| Khalti status | HTTP | Official guidance | PaymentStatus |
|---|---|---|---|
| `Completed` | 200 | Provide service | COMPLETED |
| `Pending` | 200 | Hold; contact Khalti | PENDING (rechecked) |
| `Initiated` | 200 | Payment created, not paid | INITIATED (rechecked) |
| `Refunded` | 200 | Do not provide service | REFUNDED |
| `Partially Refunded` | 200 | Hold; contact Khalti | PARTIALLY_REFUNDED |
| `Expired` | **400** | Do not provide service | EXPIRED |
| `User canceled` | **400** | Do not provide service | CANCELLED |

The driver reads `status` from the body regardless of the HTTP code. Lookup response fields: `pidx`, `total_amount`
(paisa), `status`, `transaction_id` (null until paid), `fee` (paisa), `refunded` (bool).

Generic errors: wrong key → HTTP 401 `{"detail": "Invalid token.", "status_code": 401}`; key without the `Key `
prefix → HTTP 401 `{"detail": "Authentication credentials were not provided."}`; unknown `pidx` →
`{"detail": "Not found.", "error_key": "validation_error"}` (HTTP code not documented; the driver maps any
`detail` containing "not found" to `NOT_FOUND`). Initiate validation errors come back as
`{"<field>": ["message"], "error_key": "validation_error"}`.

## Refunds

`KhaltiDriver` implements `SupportsRefund` (`Capability::Refund`, `Capability::PartialRefund`):

```php
EPay::driver('khalti')->refund(new RefundRequest(
    reference: 'ORDER-1',
    providerReference: $pidx,                 // used to look up the transaction_id when meta lacks it
    amount: Money::rupees(50),                // null = full refund
    meta: ['transaction_id' => $txn, 'mobile' => '98XXXXXXXX'], // mobile only for bank (non-wallet) refunds
));
```

- The endpoint is keyed by Khalti's **`transaction_id`** (from lookup / `PaymentResult::meta['transaction_id']`),
  not the `pidx`. Pass it in `meta['transaction_id']`; otherwise the driver runs a lookup with the `pidx` first.
- Body: `{}` for a full wallet refund, `{"amount": <paisa>}` for a partial one, plus `{"mobile": …}` for bank
  refunds. Success: `{"detail": "Transaction refund successful."}`.
- ⚠ The official page omits the HTTP method (the driver uses POST) and prints `"amount": 50.00` in the example while
  stating "the amount should be in paisa". The driver sends **paisa** like every other Khalti amount — confirm with a
  small sandbox refund before relying on partial refunds in production.
- Refunds can also be issued from the merchant dashboard.

## Quirks

- **Minimum amount is 1000 paisa (Rs 10)** ("Amount should be greater than Rs. 10, that is 1000 paisa."); the driver
  throws `GatewayException` (`providerCode = amount_too_small`) before calling Khalti. No maximum is published.
- **`pidx` is required for lookup.** `verify()` reads it from `context['provider_reference']`, then
  `context['callback']['pidx']`. Store the `providerReference` returned by `initiate()` — the package does this
  automatically when persistence is on — so a payment can be reconciled even if the user never returns.
- `PaymentResult::providerReference` is the `pidx` (stable lookup id). Khalti's `transaction_id` is in
  `meta['transaction_id']` and in `raw`.
- Amount comparison is in paisa. `fee` is reported in paisa on completed lookups.
- Lookup `refunded: true` is mapped to `REFUNDED` even if `status` still says `Completed`.
- Khalti has no webhook/IPN; reconciliation relies on lookup (the package's recheck job).
