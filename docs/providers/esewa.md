# eSewa (ePay v2)

Driver key: `esewa` · Class: `Anil\EPay\Drivers\Wallet\EsewaDriver` · Spec: `requirement.md §6.1`

Official documentation (verified 2026-10):

- https://developer.esewa.com.np/pages/Epay — form parameters, signature, status check, FAQ (current page)
- https://developer.esewa.com.np/pages/Test-credentials — sandbox credentials
- https://developer.esewa.com.np/pages/Epay-V2 — older copy of the same spec (differs in a few details, see below)

## Credentials

| Config key | Env | Notes |
|---|---|---|
| `product_code` | `ESEWA_PRODUCT_CODE` | Merchant code. Sandbox: `EPAYTEST` |
| `secret_key` | `ESEWA_SECRET_KEY` | HMAC-SHA256 secret. Sandbox: `8gBm/:&EnhH.1/q` |
| `success_url` / `failure_url` | `ESEWA_SUCCESS_URL` / `ESEWA_FAILURE_URL` | Optional; default to the package callback routes |
| `mode` | `ESEWA_MODE` | `sandbox` or `live` |

## Sandbox access

No sign-up needed. Use the public test credentials above (they are the config defaults) and log in on the
eSewa test page with the credentials printed on the official pages. The two pages disagree slightly; both sets
are reproduced here:

| Source | eSewa ID | Password | MPIN | OTP / token |
|---|---|---|---|---|
| `/pages/Test-credentials` | `9711111111`, `9711111112`, `9711111113` | `Test@123` | `1122` | `123456` |
| `/pages/Epay` | `9711111111` … `9711111114` | `Nepal@123` | `1122` | `123456` |
| `/pages/Epay-V2` (older) | `9806800001` … `9806800005` | `Nepal@123` | `1122` | `123456` |

Live credentials come from the eSewa merchant panel (`https://merchant.esewa.com.np`) after successful test transactions.

## Endpoints

| | Sandbox | Live |
|---|---|---|
| Form POST | `https://rc-epay.esewa.com.np/api/epay/main/v2/form` | `https://epay.esewa.com.np/api/epay/main/v2/form` |
| Status | `https://rc.esewa.com.np/api/epay/transaction/status/` | `https://epay.esewa.com.np/api/epay/transaction/status/` |

The official pages print two different status hosts: `/pages/Epay` says `rc.esewa.com.np` (test) and
`esewa.com.np` (live); `/pages/Epay-V2` says `uat.esewa.com.np` (test) and `epay.esewa.com.np` (live). Probed
2026-10: `rc.esewa.com.np`, `epay.esewa.com.np` and `esewa.com.np` all answer the status query with the documented
JSON; `uat.esewa.com.np` does not resolve. Override with `endpoint_override => ['status' => …]` if needed.

## Flow

1. `initiate()` returns a `PaymentRedirect` with `method = POST`; render it (`->toResponse()` / the `epay::redirect`
   view) to auto-submit the form. Fields: `amount`, `tax_amount`, `product_service_charge`, `product_delivery_charge`,
   `total_amount`, `transaction_uuid` (= your reference), `product_code`, `success_url`, `failure_url`,
   `signed_field_names`, `signature`. All are mandatory and must be non-empty (send `0` for unused charges).
2. eSewa redirects to `success_url?data=<base64 JSON>`. `handleCallback()` decodes it and verifies the HMAC over
   `signed_field_names` in the order given; a mismatch throws `InvalidSignatureException`. The result is **not** verified.
3. `verify($reference, $expectedAmount)` calls the status API. It is the only source of truth. eSewa's own advice:
   call it when no response arrives within five minutes.

## Signature

`signature = base64(HMAC-SHA256("total_amount={t},transaction_uuid={u},product_code={p}", secret_key))` with
`signed_field_names = total_amount,transaction_uuid,product_code` (mandatory fields, in that order). The callback is
verified the same way over the fields listed in its own `signed_field_names`.

The example signature printed on the official page (`4Ov7pCI1…`) does not match HMAC-SHA256 for the documented
key/message pair under either key spelling shown on the site (`8gBm/:&EnhH.1/q` and the apparent typo
`8gBm/:&EnhH.1/q(`). The driver implements standard `base64(HMAC-SHA256(message, secret))`, which is what the
sandbox accepts.

## Status values (status check API)

| eSewa | Meaning (official) | PaymentStatus |
|---|---|---|
| `COMPLETE` | Successful payment | COMPLETED |
| `PENDING` | Initiated, not completed (`ref_id` null) | PENDING |
| `FULL_REFUND` | Full payment refunded to the customer | REFUNDED |
| `PARTIAL_REFUND` | Part of the payment refunded | PARTIALLY_REFUNDED |
| `AMBIGUOUS` | Payment is in a halt state | AMBIGUOUS (rechecked) |
| `NOT_FOUND` | Session expired at eSewa (`ref_id` null) | NOT_FOUND |
| `CANCELED` | Canceled / reversed from eSewa's side | CANCELLED |

Response shape: `{product_code, transaction_uuid, total_amount, status, ref_id}` (the older page spells the id
`refId`; the driver reads both). On a server timeout the API answers `{"code": 0, "error_message": "Service is
currently unavailable"}`; the driver turns that into a `GatewayException` (`providerCode = "0"`).

## Limits and rules

- `transaction_uuid` must be unique per request and may contain **only letters, digits and hyphens**. The driver
  throws `GatewayException` (`providerCode = invalid_reference`) before redirecting if the reference contains
  anything else (e.g. an underscore).
- The customer must complete the payment within 5 minutes of logging in on the eSewa page.
- Amount limits are not published on the developer site; see https://blog.esewa.com.np/revision-in-transaction-limits/.
- Up to three optional fields can be sent as `properties[your_field_name]`; the driver does not send them (not in the
  package contract — see "Missing features" in the audit report).

## Quirks

- **Amounts are rupees**, not paisa, and are sent as compact strings (`100`, `100.5`). The status API returns floats
  such as `100.0`; the driver rounds to paisa before comparing, so `100`, `100.0` and `100.00` are equal.
- **The status API needs `total_amount`.** When you call `verify()` without `$expectedAmount`, the driver looks for
  the amount in `context['callback']` (raw callback with `data`), `context['callback']['total_amount']`,
  `context['amount']` (paisa) or `context['provider_amount']` (rupees). With none of these it throws
  `GatewayException`. The package's `CallbackController` and recheck job always pass the stored amount.
- `failure_url` receives **no payload** and is used by eSewa after a **FAILURE or PENDING** transaction;
  `handleCallback([])` returns an unverified `CANCELLED`. Always `verify()` afterwards (the package does).
- `AMBIGUOUS` means eSewa is still settling; the package schedules a recheck.
- `providerReference` on verified results is eSewa's `ref_id`; on callbacks it is `transaction_code`.
- Refunds are manual (merchant panel); there is no refund API. The driver only reports `FULL_REFUND` /
  `PARTIAL_REFUND` statuses.
- eSewa also offers a separate "Token" API (inquiry / payment / status) and an "Intent" flow for mobile apps; neither
  is part of this driver.
