# IME Pay (Web Checkout)

Driver key: `imepay` · Class: `Anil\EPay\Drivers\Wallet\ImePayDriver` · Spec: `requirement.md §6.3`

## Sources

IME Pay publishes no REST reference. `https://developer.imepay.com.np/` (now a redirect to `https://docs.khalti.com/`,
IME Pay and Khalti share the "IME Khalti Limited" group) documents only the mobile SDKs and the WooCommerce / WHMCS
plugins. The plugins themselves are the authoritative public description of the web checkout API; they are shipped
from the docs repository `https://github.com/khalti/imepay-dev-docs` (`content/assets/IME Pay WooCommerce Plugin V1.1.zip`,
`content/assets/IME Pay-whmcs V1.0.zip`, copyright IME Digital Solution Limited). Values below marked **official** were
read from that code (2026-10). Values marked ⚠ come only from community integrations
(`github.com/mukezhz/pay-np`, `github.com/AshishDhamalaAD/imepay`, `github.com/shirajp/imepay-laravel`).

## Credentials

| Config key | Env | Notes |
|---|---|---|
| `merchant_code` | `IMEPAY_MERCHANT_CODE` | |
| `module` | `IMEPAY_MODULE` | Sent as `Module: base64(module)` (official) |
| `username` / `password` | `IMEPAY_USERNAME` / `IMEPAY_PASSWORD` | HTTP Basic auth on every API call (official) |
| `response_method` | `IMEPAY_RESPONSE_METHOD` | `POST` (default, what the official plugins use) or `GET` — how IME Pay calls your return URL |
| `response_url` / `cancel_url` | `IMEPAY_RESPONSE_URL` / `IMEPAY_CANCEL_URL` | Optional |
| `mode` | `IMEPAY_MODE` | `sandbox` (staging) or `live` |

## Sandbox access

Staging credentials (merchant code, module, API username/password and a test wallet) are issued by IME Pay's
merchant team after you sign the merchant agreement; there is no self-service sandbox. IME Pay must whitelist your
server's IP address and your server must be able to reach **TCP port 7979** on the IME Pay hosts (official plugin notes).

## Endpoints

| | Staging | Live | Source |
|---|---|---|---|
| GetToken | `https://stg.imepay.com.np:7979/api/Web/GetToken` | `https://payment.imepay.com.np:7979/api/Web/GetToken` | official |
| Recheck | `https://stg.imepay.com.np:7979/api/Web/Recheck` | `https://payment.imepay.com.np:7979/api/Web/Recheck` | official |
| Checkout page | `https://stg.imepay.com.np:7979/WebCheckout/Checkout` | `https://payment.imepay.com.np:7979/WebCheckout/Checkout` | official |
| Confirm | `https://stg.imepay.com.np:7979/api/Web/Confirm` | `https://payment.imepay.com.np:7979/api/Web/Confirm` | ⚠ community |

Override with `'endpoint_override' => ['token' => …, 'confirm' => …, 'recheck' => …, 'checkout' => …]` if your kit differs.

## Flow

1. `initiate()` → `POST GetToken {MerchantCode, Amount, RefId}` (JSON, Basic auth, `Module` header) →
   `{ResponseCode, ResponseDescription, TokenId}`. `Amount` is rupees with two decimals (`110.00`), exactly as the
   official plugin sends it; the same string is reused as `TranAmount` because the checkout page validates the token
   against MerchantCode, RefId and amount.
   The driver then returns a **GET** redirect to `Checkout?data=base64("TokenId|MerchantCode|RefId|TranAmount|Method|RespUrl|CancelUrl")`
   (official WooCommerce plugin; the WHMCS plugin posts the same values as flat form fields instead).
   `PaymentRedirect::providerReference` is the `TokenId` — store it, `verify()` needs it.
2. The customer enters wallet id, PIN and OTP on the IME Pay page.
3. IME Pay calls `RespUrl` (with `Method` = `POST` by default) carrying **flat form fields**
   `ResponseCode`, `ResponseDescription`, `Msisdn`, `TransactionId`, `RefId`, `TranAmount` — this is what both official
   plugins read (`$_POST["ResponseCode"]` …); `TokenId` is **not** included. ⚠ Community integrations describe a
   `data = base64("ResponseCode|ResponseDescription|Msisdn|TransactionId|RefId|TranAmount|TokenId")` form for
   `Method = GET`. `handleCallback()` parses both.
4. When `ResponseCode = 0` and a `TokenId` is present, `handleCallback()` calls
   `Confirm {TokenId, MerchantCode, RefId, TransactionId, Msisdn}` before returning (⚠ community sources state that
   unconfirmed payments are auto-reversed; the official plugins never call Confirm and rely on Recheck). Without a
   `TokenId` in the callback the Confirm step is skipped (logged) and `verify()` runs Recheck.
5. `verify()` → `POST Recheck {MerchantCode, RefId, TokenId}` (official) → `{ResponseCode, ResponseDescription,
   TransactionId, Msisdn, RefId, TranAmount, TokenId}`.

## Status mapping

| ResponseCode | PaymentStatus | Source |
|---|---|---|
| `0` | COMPLETED | official (`ResponseCode == 0` is the only success check in both plugins) |
| `1` | FAILED | ⚠ |
| `2` | CANCELLED | ⚠ |
| `3` | FAILED (invalid) | ⚠ (one community source treats `3` as cancelled) |
| other | AMBIGUOUS | |

Mobile-SDK codes (`100` success, `101` failed, `401`/`403`/`500`) belong to the native SDKs and never appear on the web checkout.

## Quirks

- `verify()` needs the `TokenId`: pass `context['provider_reference']` (stored at initiate) or a `data` callback in
  `context['callback']`. Without one it throws `GatewayException`.
- The cancel URL receives no `data`/fields; `handleCallback([])` returns `CANCELLED`.
- `meta['transaction_id']` and `meta['msisdn']` carry IME Pay's transaction id and payer number.
- Amounts are compared in paisa after parsing `TranAmount` (`110`, `110.0` and `110.00` are equal).
