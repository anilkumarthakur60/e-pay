# Prabhu Pay

Driver key: `prabhupay` · Class: `Anil\EPay\Drivers\Wallet\PrabhuPayDriver` · Spec: `requirement.md §6.4`

## Research status (2026-10)

> ⚠ **Prabhu Pay publishes no developer documentation**, and nothing in this driver could be probed:
> `stageapi.prabhupay.com`, `api.prabhupay.com` (the hosts used here) and the community-cited `testsys.prabhupay.com`
> all fail DNS. The only public integration found is a community WooCommerce plugin, and it talks to a
> **different, OTP-based API**: `api/Epayment/GetOtp` (sends a one-time password to the customer's wallet) followed by
> `ConfirmPayment` (OTP + amount), with `"00"` as the success status. That is an on-site flow, not the hosted-redirect
> flow modelled by this driver. The `"00"` success code is the one value corroborated by that plugin; every endpoint,
> field name and status below is otherwise a guess marked `⚠ confirm with provider docs`. Reconcile against the
> merchant kit before going live and point `endpoint_override` at the real URLs.

## Credentials

| Config key | Env | Notes |
|---|---|---|
| `merchant_id` | `PRABHUPAY_MERCHANT_ID` | |
| `password` | `PRABHUPAY_PASSWORD` | Sent in every request body (never logged) |
| `return_url` / `cancel_url` | `PRABHUPAY_RETURN_URL` / `PRABHUPAY_CANCEL_URL` | Optional |
| `mode` | `PRABHUPAY_MODE` | `sandbox` (staging) or `live` |

## Sandbox access

Staging merchant id/password and a test wallet are issued by Prabhu Pay's merchant onboarding team on request.

## Endpoints (⚠ confirm with provider docs — none of these hosts resolve as of 2026-10)

| | Staging | Live |
|---|---|---|
| Initiate | `https://stageapi.prabhupay.com/api/EPayment/Initiate` | `https://api.prabhupay.com/api/EPayment/Initiate` |
| CheckStatus | `https://stageapi.prabhupay.com/api/EPayment/CheckStatus` | `https://api.prabhupay.com/api/EPayment/CheckStatus` |

Override with `endpoint_override => ['initiate' => …, 'status' => …]` if your kit differs.

## Flow (⚠ unverified)

1. `initiate()` POSTs `{merchantId, password, totalAmount, invoiceNo, productDetails[], returnUrl, cancelUrl}` and
   returns a GET redirect to `data.redirectionUrl`. `productDetails` is built from the request's line items, or a
   single row from the description when there are none.
2. Prabhu Pay returns to `returnUrl?invoiceNo=&status=` (unsigned hint).
3. `verify()` POSTs `CheckStatus {merchantId, password, invoiceNo}` and reads `data.status`, `data.amount`,
   `data.transactionId`.

## Status mapping

`00` / `Success` → COMPLETED · `Pending` → PENDING · `Failed` → FAILED · `Cancelled` → CANCELLED · anything else → AMBIGUOUS.
A non-`00` envelope whose message says "not found" → NOT_FOUND; other envelope errors throw `GatewayException`.

## Quirks

- Amounts are rupees with two decimals (`110.00`).
- The merchant password travels in the request body; it is redacted from logs and never stored in `raw` by the recorder.
