# CellPay, Namaste Pay, CG Pay, QPay, MOCO, Hamro Pay, PayWell, iPay

Spec: `requirement.md §6.5` · Base class: `Anil\EPay\Drivers\Wallet\AbstractRedirectWalletDriver`

These eight wallets are implemented as thin subclasses of `AbstractRedirectWalletDriver`, which models one generic
shape — signed `POST initiate` → redirect URL, `GET return` with the reference, signed `POST status`.
MyPay used to be in this group; it now has its own driver built from the official docs, see [mypay.md](mypay.md).

> ⚠ **None of these eight providers publishes developer documentation, and none of the guessed sandbox hosts
> resolve** (research 2026-10, see the per-provider notes below). Endpoint URLs, field names, canonical strings and
> status vocabularies in the drivers are best-known guesses marked `// ⚠ confirm with provider docs`. Each driver
> compiles, loads, and passes the shared contract tests against `Http::fake()`, but must be reconciled against the
> merchant kit you receive before going live. Every endpoint can be overridden per instance with
> `'endpoint_override' => ['initiate' => '…', 'status' => '…']`.

## Credentials (all eight)

| Config key | Env | Notes |
|---|---|---|
| `merchant_id` | `{PROVIDER}_MERCHANT_ID` | |
| `secret_key` | `{PROVIDER}_SECRET_KEY` | HMAC secret (and API key where the provider uses one) |
| `return_url` | `{PROVIDER}_RETURN_URL` | Optional |
| `mode` | `{PROVIDER}_MODE` | `sandbox` or `live` |

## Sandbox access

Sandbox credentials are issued by each provider's merchant team on request; there is no self-service portal for any
of them. Contacts found during research are listed per provider below.

## Per-provider summary

| Driver key | Class | Sandbox initiate (⚠) | Signature (⚠) | Callback signed? (⚠) |
|---|---|---|---|---|
| `cellpay` | `CellPayDriver` | `https://sandbox.cellpay.com.np/api/v1/merchant/payment/initiate` | SHA256 hex over `merchant_id\|reference\|amount` | yes |
| `namastepay` | `NamastePayDriver` | `https://uat.namastepay.com/merchant/api/v1/payment/initiate` | SHA256 hex over `merchantId\|orderId\|amount` (amount in **paisa**) | no |
| `cgpay` | `CgPayDriver` | `https://sandbox.cgpay.com.np/api/merchant/v1/initiate` | SHA512 base64 over `merchant_id=…,reference=…,amount=…` | yes |
| `qpay` | `QPayDriver` | `https://uat.qpay.com.np/api/v1/payment/request` | SHA256 hex; header `X-API-KEY: merchant_id` | yes |
| `moco` | `MocoDriver` | `https://sandbox.moco.com.np/api/v1/merchant/initiate` | SHA256 hex over `merchantId\|txnRef\|amount` | no |
| `hamropay` | `HamroPayDriver` | `https://sandbox.hamropay.com/api/v1/payment/initiate` | SHA256 hex; responses wrapped in `data`, envelope `success: bool` | no |
| `paywell` | `PayWellDriver` | `https://sandbox.paywell.com.np/api/v1/merchant/initiate` | SHA256 base64 over `merchant_id\|reference\|amount\|return_url` | yes |
| `ipay` | `IPayDriver` | `https://sandbox.ipay.com.np/api/v1/payment/initiate` | SHA256 hex; header `Authorization: Bearer secret_key` | yes |

## Research notes per provider (2026-10)

What was found when looking for official documentation. Nothing here changed driver logic; it tells you where to
start when you receive a merchant kit.

### Hamro Pay — ⚠ unofficial API lead

No official documentation; `sandbox.hamropay.com` does not resolve. A **community (unofficial) integration**
describes an API that differs from the generic redirect shape the driver implements:

| | Value (unofficial) |
|---|---|
| Client API (UAT) | `https://uat-payclient.hamropatro.com/v1/checkout/sessionId` (create session), `https://uat-payclient.hamropatro.com/v1/checkout/transaction` (look up) |
| Gateway page (UAT) | `https://uat-checkout-pay.hamropatro.com/api/checkout` |
| Headers | `Client-Id`, `Client-API-Key`, `Signature` = `base64(HMAC-SHA512(comma-joined request values, client secret))` |
| Statuses | `COMPLETED`, `FAILED`, `NOT_INITIATED`, `PENDING` |
| Limits | Rs 10 – 50,000 per transaction |
| Webhook | POST to the merchant carrying the same `Signature` header |

If Hamro Pay confirms this contract, the driver needs a session-id step before redirect, a `Client-Id` /
`Client-API-Key` / `Signature` header set, an HMAC-SHA512 base64 signer over comma-joined values, and `SupportsWebhook`
— i.e. a standalone driver rather than an `AbstractRedirectWalletDriver` subclass.

### CellPay (Cellcom)

Publishes only a **Flutter SDK**; merchant API documentation is issued by `support@cellcom` on request.
`api.cellpay.com.np` exists (the driver's live host); `sandbox.cellpay.com.np` does not resolve.

### CG Pay (Chaudhary Group)

Merchant signup at `https://cgpay.com.np/Home/SignUp`, support `support@cgpay.com.np`. No public API documentation;
`sandbox.cgpay.com.np` does not resolve.

### QPay

No public API documentation. Contact via `https://qpay.com.np/contact` or `+977-9861493364`. `uat.qpay.com.np` does
not resolve.

### Namaste Pay (Nepal Digital Payments Co. / Nepal Telecom)

`namastepay.com` publishes no developer documentation; `uat.namastepay.com` does not resolve.

### MOCO

`moco.com.np` answers HTTP 403 and publishes no documentation; `sandbox.moco.com.np` does not resolve.

### PayWell

`paywell.com.np` does not resolve at all (nor does `sandbox.paywell.com.np`); no documentation or contact found.

### iPay (Muncha)

`ipay.com.np` is operated by Muncha and publishes no developer documentation; `sandbox.ipay.com.np` does not resolve.

## Adapting a driver to the real merchant kit

Override only what differs in the subclass:

```php
protected function endpointMap(): array      // sandbox / live URLs for 'initiate' and 'status'
protected function fields(): array           // request + response field names (dotted paths allowed for responses)
protected function callbackFields(): array   // flat field names on the return URL
protected function signatureFields(): array  // logical keys signed at initiate, in order
protected function statusSignatureFields(): array
protected function callbackSignatureFields(): array   // [] = unsigned return URL
protected function canonical(array $data, array $names): string   // default "v1|v2|v3"
protected function signer(): HmacSigner      // sha256 / sha512
protected function sign(string $m): string   // hex or base64
protected function signatureMatches(string $m, string $sig): bool
protected function statusMap(): array        // native (uppercased) → PaymentStatus
protected function amountValue(Money $m): string|int   // rupees "110.00" by default; paisa for Namaste Pay
protected function parseAmount(mixed $v): ?Money
protected function headers(): array          // API-key / bearer headers
protected function isOk(array $data, int $http): bool  // envelope success check
```

If the real contract does not fit this shape (extra token step, non-HMAC auth, webhooks), write a standalone driver
extending `AbstractDriver` instead — `MyPayDriver` and `ImePayDriver` are the reference examples.

## Behaviour common to all eight

- `initiate()` fails with `GatewayException` when the envelope reports an error or no redirect URL is present.
- `handleCallback()` verifies the return-URL signature when the provider signs it and the `signature` field is present
  (`InvalidSignatureException` on mismatch); without a `status` on the callback the result is `PENDING`. Never verified.
- `verify()` POSTs the signed status request, maps the status, asserts the amount on `COMPLETED`, and returns
  `verified: true`. HTTP 404 without a status → `NOT_FOUND`. Unknown native statuses → `AMBIGUOUS` (rechecked later).
- Default status vocabulary: `SUCCESS|SUCCESSFUL|COMPLETE|COMPLETED|PAID`, `PENDING|PROCESSING`, `INITIATED`,
  `FAILED|FAIL|FAILURE|ERROR|DECLINED`, `CANCELLED|CANCELED`, `EXPIRED|TIMEOUT`, `REFUNDED`, `NOT_FOUND`.
