# connectIPS (NCHL)

Driver: `Anil\EPay\Drivers\Bank\ConnectIpsDriver` · key `connectips` · spec §6.6

Bank-account payments through Nepal Clearing House's connectIPS gateway. The customer logs into connectIPS, picks a bank account and approves the debit with an OTP.

**Official documentation** (NCHL developer portal, checked 2026-10 — the driver follows it):

| Page | URL |
|---|---|
| Merchant interface (login form, fields, TOKEN) | https://doc.connectips.com/docs_gw/connectIPS-Gateway/merchant-interface |
| Payment validation (`validatetxn`) | https://doc.connectips.com/docs_gw/connectIPS-Gateway/payment-validation |
| Transaction details (`gettxndetail`) | https://doc.connectips.com/docs_gw/connectIPS-Gateway/txn_details |
| Status list | https://doc.connectips.com/docs_gw/connectIPS-Gateway/validateTxn-getTxnDetail |
| Exception handling | https://doc.connectips.com/docs_gw/connectIPS-Gateway/exception |

## Credentials

| Config key | Env | What it is |
|---|---|---|
| `merchant_id` | `CONNECTIPS_MERCHANT_ID` | Numeric merchant id issued by NCHL (sent as a JSON integer to the APIs) |
| `app_id` | `CONNECTIPS_APP_ID` | App id (`MER-<merchant>-APP-<n>`, ≤ 15 chars); also the Basic-auth username |
| `app_name` | `CONNECTIPS_APP_NAME` | App name exactly as registered (≤ 30 chars) |
| `app_password` | `CONNECTIPS_APP_PASSWORD` | Basic-auth password for the creditor web services (sent by NCHL by e-mail) |
| `pfx_path` | `CONNECTIPS_PFX_PATH` | Absolute path to the merchant `.pfx` (PKCS#12, `CREDITOR.pfx` in UAT) |
| `pfx_password` | `CONNECTIPS_PFX_PASSWORD` | Password of the `.pfx` |
| `return_url` | `CONNECTIPS_RETURN_URL` | Informational; the real return URLs are registered with NCHL (see below) |

All six credential keys are mandatory; the driver throws `ConfigurationException` listing the missing ones.

## Endpoints

The official doc gives only paths under `https://{base_url}`; NCHL sends the host with the credentials. The hosts below are the ones every public integration uses. If your go-live mail names different hosts, set `endpoint_override`.

| | UAT | Live |
|---|---|---|
| Login page (form POST) | `https://uat.connectips.com/connectipswebgw/loginpage` | `https://login.connectips.com/connectipswebgw/loginpage` ⚠ |
| `validatetxn` | `https://uat.connectips.com/connectipswebws/api/creditor/validatetxn` | `https://connectips.com/connectipswebws/api/creditor/validatetxn` ⚠ |
| `gettxndetail` | `https://uat.connectips.com/connectipswebws/api/creditor/gettxndetail` | `https://connectips.com/connectipswebws/api/creditor/gettxndetail` ⚠ |

⚠ live hosts are not in the public doc; confirm with NCHL.

## Getting UAT access

1. Enrol through your settlement bank; the bank does KYC and forwards you to NCHL for technical enrolment. NCHL e-mails the merchant id, app id/password and the UAT `CREDITOR.pfx`.
2. Send NCHL integration support **one static success URL and one static failure URL** (localhost is allowed for testing). Nothing in the payment form can change them. Register `https://your-app/epay/callback/connectips` (success) and `https://your-app/epay/cancel/connectips` (failure).
3. Set `CONNECTIPS_MODE=sandbox`. Endpoints are fixed in the driver; a sandbox key can never hit live.
4. After NCHL certifies your UAT transactions they issue live credentials and a live `.pfx`.

## PFX handling

- Store the file under `storage/` (never `public/`), e.g. `storage/certs/connectips.pfx`, with `chmod 600`. `php artisan epay:check` verifies readability.
- The driver loads the key once per instance with `openssl_pkcs12_read` and keeps the extracted private key in memory only. It is never logged, serialized, or placed in a DTO. `var_dump($driver)` shows just the provider and mode.
- Old NCHL bundles are encrypted with RC2-40. PHP 8 built against OpenSSL 3 cannot read those without the legacy provider. Re-export once with modern ciphers:

  ```bash
  openssl pkcs12 -in CREDITOR.pfx -nodes -out tmp.pem
  openssl pkcs12 -export -in tmp.pem -out connectips.pfx -certpbe AES-256-CBC -keypbe AES-256-CBC -macalg sha256
  rm tmp.pem
  ```

## Flow

```php
$redirect = EPay::driver('connectips')->initiate(
    new PaymentRequest(Money::rupees(1500), reference: 'INV-1042', description: 'Invoice 1042')
);
return $redirect; // renders an auto-submitting form to the connectIPS login page
```

- `initiate()` builds the form fields (`application/x-www-form-urlencoded`):

  | Field | Limit | Value |
  |---|---|---|
  | `MERCHANTID` | int, 20 | `merchant_id` |
  | `APPID` | 15 | `app_id` |
  | `APPNAME` | 30 | `app_name` |
  | `TXNID` | 20, unique per app | reference (longer → `InvalidArgumentException`) |
  | `TXNDATE` | 10 | `DD-MM-YYYY` |
  | `TXNCRNCY` | 3 | `NPR` |
  | `TXNAMT` | int, 20 | **paisa** |
  | `REFERENCEID` | 20 | `meta.reference_id` or the reference |
  | `REMARKS` | 50 | `meta.remarks` or description (cut) |
  | `PARTICULARS` | 100 | `meta.particulars` or description (cut) |
  | `TOKEN` | 512 | `base64(SHA256withRSA("MERCHANTID=..,APPID=..,APPNAME=..,TXNID=..,TXNDATE=..,TXNCRNCY=..,TXNAMT=..,REFERENCEID=..,REMARKS=..,PARTICULARS=..,TOKEN=TOKEN"))` |

- connectIPS returns the browser to the registered success URL with `?TXNID=...` and nothing else (no signature, no status) after the OTP; the failure URL (also `?TXNID=`) is hit when the user presses *Return*. `handleCallback()` therefore always yields `Pending`/unverified.
- `verify($reference, $expectedAmount)` POSTs `validatetxn` with Basic auth (`APPID:app_password`) and JSON `{merchantId, appId, referenceId: <TXNID>, txnAmt: <paisa>, token}`, `token = SHA256withRSA("MERCHANTID=..,APPID=..,REFERENCEID=..,TXNAMT=..")`. The response is `{merchantId, appId, referenceId, txnAmt, token: null, status, statusDesc}`.

| `status` | `statusDesc` | Meaning | PaymentStatus |
|---|---|---|---|
| `SUCCESS` | `TRANSACTION SUCCESSFUL` | paid | `Completed` (amount asserted against `txnAmt`) |
| `FAILED` | `TRANSACTION UNSUCCESSFUL` | debit or credit failed | `Failed` |
| `ERROR` | `TRANSACTION NOT FOUND` | customer never performed the transaction | `Ambiguous` (recheck job retries) |
| `ERROR` | `TRANSACTION INCOMPLETE` | customer left before the OTP | `Ambiguous` |

`transactionDetail($reference, $paisa)` calls `gettxndetail` (same auth and body) and returns the raw array: `debitBankCode`, `txnId` (NCHL id), `batchId`, `txnDate` (epoch ms), `chargeAmt` (paisa), `chargeLiability` (`CG` customer / `MN` merchant), `refId`, `remarks`, `particulars`, `creditStatus` (`000`, `999`, `DEFER` = success). Useful for the real fee and reconciliation.

## Errors (official)

| HTTP | When | Fix |
|---|---|---|
| 403 "session expired" after captcha | browser blocks connectIPS cookies | — |
| 403 "session expired" after OTP | success/failure URLs not registered | register them |
| 401 on `validatetxn`/`gettxndetail` | wrong Basic-auth credentials | check `app_id` / `app_password` |
| 403 "multiple gateway payments at once" | duplicate `TXNID` in a session | new reference per attempt |

## Quirks

- **The amount is required to verify.** `validatetxn` does not look transactions up by id alone. `verify()` uses, in order: `$expectedAmount`, `$context['amount']` (paisa), `$context['callback']['TXNAMT']`. With none of them it throws `GatewayException` before making a request. The package callback controller passes the stored transaction amount, so this only bites when persistence is disabled or you call `verify()` by hand; then pass `['amount' => 150000]`.
- `TXNAMT` is **paisa**, not rupees. `Money::rupees(100)` is sent as `10000`; the response echoes it as a string (`"10000"`, sometimes `"10000.00"`).
- `TXNID` and `REFERENCEID` are limited to 20 characters; `REMARKS` is cut at 50 and `PARTICULARS` at 100. A longer reference throws `InvalidArgumentException` rather than being truncated (truncation could collide).
- There is no webhook/IPN and no refund API in the connectIPS gateway spec; reconcile with `gettxndetail` or the NCHL merchant portal.
- Override an endpoint for QA with `endpoint_override => ['validate' => '...']`.
