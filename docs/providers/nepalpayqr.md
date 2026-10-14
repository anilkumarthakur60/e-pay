# NEPALPAY QR (NCHL)

Driver: `Anil\EPay\Drivers\Bank\NepalPayQrDriver` · key `nepalpayqr` · spec §3.2 #17, §6.8 · P2

Dynamic merchant QR issued through NCHL's National Payments Interface. The customer scans with any NEPALPAY-enabled banking app or wallet; NPI confirms by calling your `confirm-payment` webhook, and you can query the status with the merchant transaction report.

**Official documentation** (NCHL developer portal, checked 2026-10 — the driver follows it):

| Page | URL |
|---|---|
| Merchant QR generation (`generateQR`) | https://doc.connectips.com/docs/NepalPAY-QR/Merchant-QR-generation/introduction |
| API specification details (§7.5 generateQR, §7.7 payment confirmation) | https://doc.connectips.com/docs/NepalPAY-QR/NEPALPAY%20API%20Specification/API%20Specification%20Details |
| Merchant transaction report | https://doc.connectips.com/docs/NepalPAY-QR/Transaction-Report/transaction_report |
| Response codes | https://doc.connectips.com/docs/NepalPAY-QR/NEPALPAY%20API%20Specification/Annexure |
| Websocket status channel (not implemented) | https://doc.connectips.com/docs/NepalPAY-QR/NEPALPAY-QR-Websocket/api_specification |

## Credentials

| Config key | Env | What it is |
|---|---|---|
| `acquirer_id` | `NEPALPAYQR_ACQUIRER_ID` | Acquirer id of your bank, e.g. `00001701` |
| `merchant_id` | `NEPALPAYQR_MERCHANT_ID` | Creditor id / merchant code, e.g. `17012UVSTIR` |
| `merchant_name` | `NEPALPAYQR_MERCHANT_NAME` | ≤ 25 chars |
| `merchant_category_code` | `NEPALPAYQR_MCC` | 4-digit MCC |
| `merchant_city` | `NEPALPAYQR_MERCHANT_CITY` | |
| `merchant_country` | `NEPALPAYQR_MERCHANT_COUNTRY` | defaults to `NP` |
| `merchant_postal_code` | `NEPALPAYQR_MERCHANT_POSTAL_CODE` | |
| `store_label` | `NEPALPAYQR_STORE_LABEL` | ≤ 25 chars (mandatory in the API) |
| `terminal_label` | `NEPALPAYQR_TERMINAL_LABEL` | optional, ≤ 25 chars |
| `user_id` | `NEPALPAYQR_USER_ID` | NPI user id issued to the merchant; last element of the token string |
| `api_username` / `api_password` | `NEPALPAYQR_API_USERNAME` / `_PASSWORD` | HTTP Basic credentials for the NPI APIs |
| `pfx_path` / `pfx_password` | `NEPALPAYQR_PFX_PATH` / `_PASSWORD` | Merchant `NPI.pfx` for SHA256withRSA tokens (handling as in `connectips.md`) |
| `nchl_public_cert` | `NEPALPAYQR_NCHL_PUBLIC_CERT` | PEM of NCHL's signing certificate; verifies the webhook signature |
| `webhook_username` / `webhook_password` | `NEPALPAYQR_WEBHOOK_USERNAME` / `_PASSWORD` | Basic credentials you give NCHL for calling your webhook (optional but recommended) |
| `qr_image` | `NEPALPAYQR_QR_IMAGE` | `true` (default) also returns a base64 PNG |
| `qr_page_url` | `NEPALPAYQR_PAGE_URL` | Your page that renders the QR, used by `initiate()` |

The first thirteen (everything down to `pfx_password`, except `merchant_country` and `terminal_label`) are mandatory.

## Endpoints

The official doc gives paths under `https://<host:port>` only; NCHL sends the hosts with the merchant kit. **Set them through `endpoint_override`** — the defaults below are guesses:

| | UAT (⚠ guess) | Live (⚠ guess) |
|---|---|---|
| `qr` (`POST /qr/generateQR`) | `https://uat.connectips.com/qr/generateQR` | `https://connectips.com/qr/generateQR` |
| `report` (`POST /nQR/v1/merchanttxnreport`) | `https://uat.connectips.com/nQR/v1/merchanttxnreport` | `https://connectips.com/nQR/v1/merchanttxnreport` |

```php
'nepalpayqr' => [
    // ...
    'endpoint_override' => ['qr' => 'https://<host>/qr/generateQR', 'report' => 'https://<host>/nQR/v1/merchanttxnreport'],
],
```

## Getting access

Merchants obtain NEPALPAY QR through their bank; for dynamic QR integration contact the bank or NCHL (`nepalpay-qr` desk via nchl.com.np). Ask for: acquirer id, merchant code, the NPI user id, API Basic credentials, the UAT `NPI.pfx`, NCHL's public certificate, the hosts, and register `https://your-app/epay/webhook/nepalpayqr` as the `confirm-payment` endpoint together with the Basic credentials NCHL must use.

## Usage

### Render the QR yourself (recommended)

```php
$qr = EPay::driver('nepalpayqr')->generateQr(
    new PaymentRequest(Money::rupees('250.75'), reference: 'TBL4-001', description: 'Table 4')
);

$qr->qrString;          // EMVCo payload (pointOfInitialization 12)
$qr->imageDataUri;      // data:image/png;base64,... when qr_image is true, else null
$qr->providerReference; // validationTraceId — keep it, the status API needs it
```

Then wait for the webhook on `/epay/webhook/nepalpayqr` or poll `EPay::driver('nepalpayqr')->verify('TBL4-001', $amount, ['provider_reference' => $qr->providerReference])` (the recheck job passes the stored `provider_reference` automatically).

### Through `initiate()`

`initiate()` calls `generateQr()` and returns a GET redirect to `qr_page_url?reference=<reference>`; NCHL has no hosted QR page. The redirect's `meta` carries `qr_string`, `qr_image` and `validation_trace_id`, and the stored transaction's `provider_reference` is the validationTraceId. Without `qr_page_url` it throws `ConfigurationException`.

## API details (official)

**generateQR** — `POST /qr/generateQR`, `Authorization: Basic base64(api_username:api_password)`, JSON:

| Field | Value |
|---|---|
| `pointOfInitialization` | `12` (dynamic) |
| `acquirerId`, `merchantId`, `merchantName` (≤25), `merchantCategoryCode` (int), `merchantCity`, `merchantCountry`, `merchantPostalCode` | from config |
| `transactionCurrency` | `524` (NPR) |
| `transactionAmount` | NPR with two decimals (`250.75`), **not paisa** |
| `billNumber`, `referenceLabel` | the reference (≤ 25, longer → `InvalidArgumentException`) |
| `storeLabel`, `terminalLabel?`, `purposeOfTransaction?` (≤25) | config / `meta.purpose` or description |
| `qrImage` | `true` → `data.qrImage` (base64 PNG) in addition to `data.qrString` |
| `token` | `base64(SHA256withRSA("acquirerId, merchantId, merchantCategoryCode, 524, transactionAmount, billNumber, userId"))` — the doc joins with `", "` (comma + space); `NepalPayQrDriver::TOKEN_SEPARATOR` |

Success: `{timestamp, responseCode: "000", responseStatus: "SUCCESS", responseMessage, data: {validationTraceId, qrString, qrImage?}}`. Errors: `400 PARAMETER VALIDATION ERROR` (with `fieldErrors`), `E003 INVALID TOKEN`, `E010 RECORD NOT FOUND` (merchant unknown), `E999 ERROR` → `GatewayException`.

**Payment confirmation webhook** — NPI `POST`s to your endpoint (`/nepalpay/confirm-payment` in the doc; the package route is `/epay/webhook/nepalpayqr`) with Basic auth and JSON `{txnDate (yyyy-MM-dd HH:mm:ss), txnAmount, chargeAmt, merchantId, storeLabel, terminalId, merchantName, rpstxnId, validationTraceId, paymentRef, merchantBillNo, status (SUCCESS|PENDING|FAILED), statusDesc, remarks, signature, channel (CIPS|MB|WAL), payerMobile, sessionNo, extraPaymentParams}`.
`signature = base64(SHA256withRSA("merchantBillNo,merchantId,merchantName,paymentRef,channel,payerMobile,sessionNo"))` signed by NCHL — verified with `nchl_public_cert`. `verifyWebhookSignature()` also checks the Basic credentials when `webhook_username` is set.
NPI expects the reply `{txnDate, status, message, merchantBillNo, paymentRef, signature}` with `signature` over `"txnDate,status,message,merchantBillNo,paymentRef"` signed with **your** PFX. `handleWebhook()` puts it in `$result->meta['webhook_response']` and `webhookResponse($payload)` builds it on demand; see "Core change" below.

**Merchant transaction report** — `POST /nQR/v1/merchanttxnreport` `{validationTraceId, merchantId, acquirerId}` → `{responseCode: "200", responseStatus, responseBody: [{nQrTxnId, amount (NPR), transactionFee, debitStatus, creditStatus, tranType (PMT|RFND), merchantBillNo, merchantTxnRef, sessionSrlNo, payerMobileNumber, instrument, ...}]}`. Several records can come back for one trace id (a failed attempt followed by a successful one); the driver picks the successful one. Auth for this endpoint is not stated in the doc; the driver sends the same Basic credentials (⚠).

| `debitStatus` | `creditStatus` | PaymentStatus |
|---|---|---|
| `000` | `000`, `DEFER`, `999` | `Completed` (official finality rule; amount asserted) |
| `000` | anything else (`ENTR`, null) | `Pending` |
| empty / `ENTR` | – | `Pending` |
| other (`999`, `1000`, …) | – | `Failed` |
| no `PMT` record | – | `Pending` (QR not paid yet) |

## Core change needed for the signed webhook reply

`WebhookController` currently answers `{"ok": true, "status": ...}`. NPI expects the signed body described above. Suggested change (core, not done here): when `$result->meta['webhook_response']` is set, return it as the JSON response (HTTP 200). Until then NPI will receive an unsigned acknowledgement; ask NCHL whether they tolerate it.

## Quirks

- QR payments have no browser return. Completion arrives by webhook or by polling; schedule the recheck job for `Pending` transactions with a short backoff. `handleCallback()` is only a provisional `Pending`.
- The webhook signature covers `merchantBillNo, merchantId, merchantName, paymentRef, channel, payerMobile, sessionNo` but **not the amount**; the webhook controller re-verifies with the report API whenever `verified` is false, and you should compare `txnAmount` with your order in any custom handler.
- Amounts are NPR with two decimals everywhere (generateQR, webhook, report) — unlike connectIPS.
- The static-QR variant (`pointOfInitialization 11`, no amount in the token) and the websocket channel (`/nqrws`, RSA-encrypted API token) are documented but not implemented.
- The refund API (`POST /nQR/v1/refund`) is an acquirer-side API (bank → NPI), not a merchant API; request refunds through your bank.
