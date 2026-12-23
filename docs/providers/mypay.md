# MyPay (Smart Digital Nepal)

Driver key: `mypay` · Class: `Anil\EPay\Drivers\Wallet\MyPayDriver` · Spec: `requirement.md §6.5`

## Sources

Official merchant documentation: <https://docs.mypay.com.np/merchants> (verified 2026-10). The sandbox was probed with
the published sandbox API key `urhYBpW+9sl8NjBb/ek3fzy0OqdXAQAlQw4TWUo92v8=`; the endpoints, field names, envelopes
and status codes below are what the docs state and what the sandbox answered. Nothing in this driver is marked ⚠.

## Credentials

| Config key | Env | Notes |
|---|---|---|
| `merchant_id` | `MYPAY_MERCHANT_ID` | Sent as `MerchantId` in the initiate body |
| `secret_key` | `MYPAY_SECRET_KEY` | The merchant **API key**, sent as the `API_KEY` header on every call |
| `username` / `password` | `MYPAY_USERNAME` / `MYPAY_PASSWORD` | Merchant login, sent as `UserName` / `Password` in the initiate body (redacted from logs) |
| `return_url` | `MYPAY_RETURN_URL` | Optional; defaults to the package callback route |
| `mode` | `MYPAY_MODE` | `sandbox` or `live` |

## Sandbox access

Register a merchant account on the MyPay merchant portal; sandbox credentials (merchant id, username/password and an
API key) are issued from the portal. The sandbox API key printed in the official docs is the one quoted above.

## Endpoints

| | Sandbox | Live |
|---|---|---|
| Initiate | `https://stagingapi1.mypay.com.np/api/use-mypay-payments` | `https://smartdigitalnepal.com/api/use-mypay-payments` |
| Status | `https://stagingapi1.mypay.com.np/api/use-mypay-payments-status` | `https://smartdigitalnepal.com/api/use-mypay-payments-status` |

Override with `'endpoint_override' => ['initiate' => …, 'status' => …]` if your kit differs.

## Flow

1. `initiate()` → `POST use-mypay-payments` (JSON, header `API_KEY: {secret_key}`, **no signature**) with
   `{OrderId, Amount, UserName, Password, MerchantId, ReturnUrl, Remarks}`.
   `Amount` is rupees with two decimals (`110.00`). `OrderId` is your reference and must be **at least 6 characters**;
   shorter ids are rejected locally with `GatewayException` (`providerCode = invalid_reference`).
   Success: `{MerchantTransactionId, RedirectURL, Message, ReponseCode: 1, status: true}` (the docs really spell it
   `ReponseCode`) → GET redirect to `RedirectURL`. `PaymentRedirect::providerReference` is the `MerchantTransactionId`;
   the manager stores it on the transaction because `verify()` needs it.
   Errors: HTTP 400 `{status: false, ReponseCode: 3, Message}` → `GatewayException` carrying `Message` and the code.
2. The customer pays on the MyPay page. MyPay sends the browser to
   `ReturnUrl?GatewayTransactionId=&MerchantTransactionId=&TrnxId=` (`TrnxId` = your `OrderId`). The query string is
   **unsigned** and has the **same shape on success and on cancel**, so `handleCallback()` returns `PENDING`
   (`verified: false`, `providerReference = MerchantTransactionId`, `meta.gateway_transaction_id`) and the callback
   controller always proceeds to `verify()`.
3. `verify()` → `POST use-mypay-payments-status {MerchantTransactionId}` (or `{GatewayTransactionId}`), resolved from
   `context['provider_reference']` (stored at initiate), then `context['callback']['MerchantTransactionId']`, then
   `context['callback']['GatewayTransactionId']`. Without any of them `GatewayException` (`missing_provider_reference`)
   is thrown: MyPay cannot look a transaction up by `OrderId` alone.

## Status mapping

| `Status` | Meaning | PaymentStatus |
|---|---|---|
| `1` | Success | COMPLETED |
| `2` | Failed | FAILED |
| `3` | Cancelled | CANCELLED |
| `4` | Pending | PENDING |
| `5` | Incomplete | PENDING |
| other | | AMBIGUOUS (rechecked later) |

HTTP 400 `{status: false, Message: "Order Not Found"}` → NOT_FOUND (`verified: true`). Any other error envelope or a
non-JSON body throws `GatewayException`.

## Quirks

- **The status response carries no amount.** The paid amount therefore cannot be asserted against the provider. When
  `verify()` is called with an expected amount (the manager passes the stored transaction amount) and the status is
  COMPLETED, `amount` is `null` and `meta['amount_unverified']` is `true`. The payment still completes, and the flag is
  saved in the transaction's `meta`. `AmountMismatchException` is never thrown by this driver. The amount sent at
  initiate is the amount MyPay should have charged. Check MyPay's settlement report before shipping high-value orders.
- There is no request signature at all; the API key header plus the merchant username/password are the only
  authentication. Keep `MYPAY_SECRET_KEY` and `MYPAY_PASSWORD` out of logs (both are redacted by the package).
- No cancel URL is sent: MyPay returns to `ReturnUrl` in every case.
