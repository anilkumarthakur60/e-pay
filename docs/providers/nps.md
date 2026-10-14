# Nepal Payment Solution (NPS)

Driver: `nps` (`Anil\EPay\Drivers\Card\NpsDriver`) — aggregator exposing cards, wallets and
e-banking behind one gateway page. Spec: `requirement.md` §6.11.

## Credentials

| Config key | Env | Required |
|---|---|---|
| `merchant_id` | `NPS_MERCHANT_ID` | yes |
| `merchant_name` | `NPS_MERCHANT_NAME` | yes — must match what NPS registered, it is part of every signature |
| `api_username` | `NPS_API_USERNAME` | yes — Basic auth user for the API |
| `api_password` | `NPS_API_PASSWORD` | yes |
| `secret_key` | `NPS_SECRET_KEY` | yes — HMAC-SHA512 key |
| `return_url` | `NPS_RETURN_URL` | no — defaults to `epay.urls.success` / package callback |
| `mode` | `NPS_MODE` | no — `sandbox` or `live` |
| `endpoint_override` | — | no — keys `gateway`, `get_process_id`, `check_status`, `service_charge`, `instruments` |

Endpoints:

| | Sandbox | Live |
|---|---|---|
| API base | `https://apisandbox.nepalpayment.com/` (verified) | ⚠ `https://api.nepalpayment.com/` **does not resolve** — set `endpoint_override` from the merchant kit |
| Gateway | `https://gatewaysandbox.nepalpayment.com/Payment/Index` (verified) | `https://gateway.nepalpayment.com/Payment/Index` (host verified) |

## What is verified (Oct 2026)

NPS does not publish its Checkout API ("OnePG Payment Gateway Integration Guide"); it is sent
to merchants after onboarding at <https://nepalpayment.com/>. The following was confirmed by
probing the hosts without credentials:

- `apisandbox.nepalpayment.com` serves "NPX - OnePG API" and the four endpoints
  `GetProcessId`, `CheckTransactionStatus`, `GetServiceCharge`, `GetPaymentInstrumentDetails`
  exist at the root path (GET → 405, unknown paths → 404).
- Authentication is HTTP Basic: a POST without credentials answers 401
  `WWW-Authenticate: Basic realm="Username and Password Mandatory"`.
- A POST with wrong credentials answers HTTP 200
  `{"code":"1","message":"Error","errors":[{"error_code":"400","error_message":"Unauthorized Access"}]}`,
  i.e. the `{code, message, errors[], data}` envelope the driver parses, and `code !== "0"` means failure.
- `gatewaysandbox.nepalpayment.com` / `gateway.nepalpayment.com` show "Welcome To OnePG Gateway!";
  `/Payment/Index` redirects to `/Error` when posted without a valid `ProcessId`.

⚠ Still unverified and taken from `requirement.md` §6.11: the live API host, the signature
recipe (HMAC-SHA512 over ksort-ed values, hex), the exact field names of the `data` objects,
the `Status` values and the instrument list shape. Check them against the integration guide
and adjust `NpsDriver` where marked `⚠`.

## Onboarding

1. Apply at nepalpayment.com (merchant signup) or via your bank. NPS issues sandbox
   credentials (merchant id/name, API user, secret) by email within a few days.
2. Register your `ResponseUrl` domain with NPS; they allow-list it.
3. After UAT sign-off NPS issues live credentials; only `NPS_MODE` and the keys change.

## Signature

Every API request body and the gateway form carry `Signature`:

```
Signature = hex( HMAC-SHA512( concat(values of all other fields, sorted by key name), secret_key ) )
```

Values are concatenated with **no separator**, in `ksort` order of the field names
(`Amount`, `MerchantId`, `MerchantName`, `MerchantTxnId`, `ProcessId`, ...). Fields with a
null/empty value are omitted before signing and are not sent.

## Flow

1. `initiate()` → `POST GetProcessId {MerchantId, MerchantName, Amount, MerchantTxnId, Signature}`
   (Basic auth, JSON) → `data.ProcessId`. Then a POST form to the gateway with
   `MerchantId, MerchantName, Amount, MerchantTxnId, ProcessId, TransactionRemarks,
   InstrumentCode?, ResponseUrl, Signature`. `Amount` is rupees with 2 dp.
   Pass `meta['instrument_code']` on the `PaymentRequest` to pre-select an instrument.
2. NPS redirects the customer to `ResponseUrl?MerchantTxnId=...&GatewayTxnId=...`. The GET is
   unsigned, so `handleCallback()` returns PENDING / unverified; always call `verify()`.
3. `verify()` → `POST CheckTransactionStatus {MerchantId, MerchantName, MerchantTxnId, Signature}`
   → `data.Status` is mapped, `data.Amount` asserted, `GatewayReferenceNo` becomes
   `providerReference`, `ServiceCharge` becomes `fee`.

## Status mapping

| NPS `Status` | Status |
|---|---|
| `Success` | COMPLETED |
| `Pending` | PENDING |
| `Fail` | FAILED |
| `Cancel` | CANCELLED |
| other | AMBIGUOUS |

## Extras

```php
$driver = EPay::driver('nps');

/** @var \Anil\EPay\DTO\Instrument[] $list  code, name, type (Wallet|EBanking|Card), logoUrl */
$list = $driver->instruments();                       // GetPaymentInstrumentDetails

$fee = $driver->serviceCharge(Money::rupees(1000), 'ESEWA');   // GetServiceCharge → Money
```

`supports(Capability::Instruments)` is true for this driver.

## Quirks

- `MerchantName` participates in the signature: a trailing space or different casing from
  the NPS registration yields "Invalid signature" from `GetProcessId`.
- API responses are `{code, message, errors, data}`; any `code` other than `"0"` is raised as
  `GatewayException` with `providerCode` set to that code and `raw` holding the full body.
- The sandbox gateway shows its own instrument chooser; in UAT pick any wallet and use the
  OTP shown on screen. NPS has no fixed test card; cards in sandbox are routed to the acquiring
  bank's test host, so use the bank's test card (e.g. Visa `4111 1111 1111 1111`).
- `MerchantTxnId` must be unique per attempt; re-using one makes `GetProcessId` fail.
