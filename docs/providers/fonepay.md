# Fonepay (F1Soft)

Driver: `Anil\EPay\Drivers\Bank\FonepayDriver` · key `fonepay` · spec §6.7

Redirect checkout on the Fonepay network: the customer pays from a member bank's mobile banking app or by scanning the Fonepay QR shown on the hosted page. Optionally, the Dynamic QR API lets you render a Fonepay QR in your own UI.

**Documentation status.** Fonepay has no public developer portal; the merchant kit is handed out by the acquiring bank. The driver was cross-checked (2026-10) against five independent public integrations that transcribe that kit — Fonepay's own Java sample ([mmPublicRepo/Fonepay-Java](https://github.com/mmPublicRepo/Fonepay-Java)), [pasls/omnipay-fonepay](https://github.com/pasls/omnipay-fonepay), [@arbyte/fonepay](https://www.npmjs.com/package/@arbyte/fonepay), [mukezhz/pay-np](https://github.com/mukezhz/pay-np) and [voidarchive/nepal-payment-go](https://github.com/voidarchive/nepal-payment-go) — which agree on every URL, parameter and HMAC string. The Dynamic QR API follows *Fonepay Dynamic QR API Documentation v1.1 (July 2024)*, reproduced at [DexA1948/fonepay-dynamic-qr-demo](https://github.com/DexA1948/fonepay-dynamic-qr-demo/blob/master/API_Details.md). Ask your bank for the current kit and confirm in the dev environment.

## Credentials

| Config key | Env | What it is |
|---|---|---|
| `merchant_code` | `FONEPAY_PID` | Merchant code (`PID`), e.g. `NBQM` for the shared dev merchant |
| `secret_key` | `FONEPAY_SECRET_KEY` | HMAC-SHA512 shared secret |
| `return_url` | `FONEPAY_RETURN_URL` | Optional. Defaults to the package route `/epay/callback/fonepay` |
| `qr_username` | `FONEPAY_QR_USERNAME` | Optional. Dynamic QR API username; enables `generateQr()` / `Capability::Qr` |
| `qr_password` | `FONEPAY_QR_PASSWORD` | Optional. Dynamic QR API password |

`merchant_code` and `secret_key` are mandatory.

## Endpoints

| | Dev | Live |
|---|---|---|
| Merchant request (redirect) | `https://dev-clientapi.fonepay.com/api/merchantRequest` | `https://clientapi.fonepay.com/api/merchantRequest` |
| Verification | `https://dev-clientapi.fonepay.com/api/merchantRequest/verificationMerchant` | `https://clientapi.fonepay.com/api/merchantRequest/verificationMerchant` |
| Dynamic QR request | `https://uat-new-merchant-api.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrDownload` | `https://merchantapi.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrDownload` |
| Dynamic QR status | `https://uat-new-merchant-api.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrGetStatus` | `https://merchantapi.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrGetStatus` |

Older kits name the QR dev host `dev-merchantapi.fonepay.com`; use `endpoint_override => ['qr' => ..., 'qr_status' => ...]` if yours does.

## Getting dev access

1. Apply through your bank (any Fonepay member bank) or write to `merchant@fonepay.com`; F1Soft assigns a merchant code and secret.
2. Public tutorials use the shared dev merchant `PID=NBQM` with secret `a7e3512f5032480a83137793cb2021dc` against `dev-clientapi.fonepay.com`; the QR kit lists `merchantCode=fonepay123`, secret `fonepay`, username `bijayk`, password `password` for `uat-new-merchant-api`. Treat them as throwaway and never reuse them in live config.
3. Dev payments are completed in the dev bank login (currently Global IME): any 10-digit mobile number starting with `98`, any password, any OTP.
4. Set `FONEPAY_MODE=sandbox` for dev endpoints, `live` for `clientapi.fonepay.com`.

## Flow

```php
return EPay::driver('fonepay')->initiate(
    new PaymentRequest(Money::rupees('100.00'), reference: 'TEST-1', description: 'Order 1', meta: ['remarks2' => 'Table 4'])
);
```

- `initiate()` is a GET redirect with `PID, MD=P, AMT (rupees, 2 dp), CRN=NPR, DT (MM/DD/YYYY), R1 (description, ≤160), R2 (meta.remarks2 or `N/A`), RU, PRN (reference, ≤25), DV`.
  `DV = hex(HMAC-SHA512("PID,MD,PRN,AMT,CRN,DT,R1,R2,RU", secret))`.
- Fonepay sends the browser back to `RU` with `PRN, PID, PS, RC, UID, BC, INI, P_AMT, R_AMT, DV`. `DV` is uppercase hex; the driver recomputes it over `"PRN,PID,PS,RC,UID,BC,INI,P_AMT,R_AMT"` (case-insensitive compare) and throws `InvalidSignatureException` on any mismatch, so a tampered amount or status never reaches your code.
- `verify()` GETs `verificationMerchant?PRN&PID&BID&AMT&UID&DV` with `DV = HMAC-SHA512("PID,AMT,PRN,BID,UID")`. **The response is XML**, e.g. `<MerchantRequest><success>true</success><message>..</message><response_code>successful</response_code><statusCode>0</statusCode></MerchantRequest>`; the driver parses XML and JSON.

| Source | Native | PaymentStatus |
|---|---|---|
| callback | `RC=cancelled` | `Cancelled` (verified) |
| callback | `PS=true` (or `success`), `RC=successful` | `Completed` (unverified until `verify()`) |
| callback | `PS=true`, other `RC` | `Pending` |
| callback | `PS=false` | `Failed` |
| verify | `success=true`, `response_code` empty or `successful` | `Completed` (amount asserted when `txnAmount` is returned) |
| verify | `success=true`, other code | `Ambiguous` |
| verify | `success=false` | `Failed`, or `Cancelled` when the message says so |
| verify | no `success` element | `Ambiguous` |

## Dynamic QR (optional)

```php
$qr = EPay::driver('fonepay')->generateQr(new PaymentRequest(Money::rupees(14), 'TBL4-001', 'test1', meta: ['remarks2' => 'test2']));
$qr->qrString;                          // EMV string to encode into a QR
$qr->raw['thirdpartyQrWebSocketUrl'];   // optional push channel (wss://...), see the kit
EPay::driver('fonepay')->qrStatus('TBL4-001', Money::rupees(14));   // or status('TBL4-001') / verify() without callback data
```

- Request `POST thirdPartyDynamicQrDownload` JSON `{amount ("14" or "14.5"), remarks1 (≤25), remarks2 (≤25), prn (≤25, unique), merchantCode, dataValidation, username, password}` with `dataValidation = hex(HMAC-SHA512("AMOUNT,PRN,MERCHANT-CODE,REMARKS1,REMARKS2"))`. Success `{success: true, status: "CREATED", qrMessage, thirdpartyQrWebSocketUrl}`; errors `{errorCode: 406, message: "Data Validation Failed" | "Invalid Merchant Code" | "Invalid username"}`.
- Status `POST thirdPartyDynamicQrGetStatus` `{prn, merchantCode, dataValidation = HMAC("PRN,MERCHANT-CODE"), username, password}` → `{paymentStatus: success|failed, fonepayTraceId, merchantCode, prn}`. The API returns no amount, so `Completed` carries the expected amount. The kit's "pending" example is identical to "failed"; so for the first 24 hours `EPay::confirm()`, the QR page and the automatic checks keep a "failed" QR payment pending.
- `verify()` falls back to `qrStatus()` when no signed callback data (BID/UID) is available and QR credentials are configured. For stored payments this happens only if the payment has a QR.
- The websocket push (`merchantEndPoint`, payload `transactionStatus.paymentSuccess`) is not implemented; the kit says to call the status API after any push anyway.

## Quirks

- **`verify()` needs data that only the callback has.** `verificationMerchant` requires `BID` (bank id, callback field `BC`) and `UID` (Fonepay trace id). The package callback controller forwards the callback payload as `$context['callback']`; when calling by hand pass `['callback' => $payload]` or `['bid' => ..., 'uid' => ..., 'amount' => <paisa>]`. Without them (and without QR credentials) it throws `GatewayException` before any request is made. There is no way to query a redirect transaction by `PRN` alone.
- `AMT` is rupees with exactly two decimals (`"100.00"`); the DV is computed over the exact string sent.
- `DT` uses the US order `MM/DD/YYYY`.
- `R2` must be non-empty; the driver sends `N/A` when you give nothing.
- `RU` must be the package callback (or your own route that calls `handleCallback()` then `verify()`), never the "thank you" page, otherwise the signature is never checked. The driver therefore ignores `epay.urls.success` and uses `return_url` or the package route.
- `PRN` is limited to 25 characters (some kits say 3–25); longer references throw `InvalidArgumentException`.
- `DV` values are redacted from logs by the package redactor.
- Fonepay has no refund or IPN/webhook API in the public kits.
