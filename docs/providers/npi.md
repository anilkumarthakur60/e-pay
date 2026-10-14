# NCHL NPI (National Payments Interface)

Driver: `Anil\EPay\Drivers\Bank\NpiDriver` · key `npi` · spec §6.8 · P1 · **⚠ unverified placeholder**

## What NPI really is

The official NPI specification is public on NCHL's developer portal (checked 2026-10):

| Page | URL |
|---|---|
| API specifications | https://npidoc.connectips.com/docs/NPI/NPI_Specification/api_specifications |
| Security / OAuth 2.0 | https://npidoc.connectips.com/docs/NPI/NPI_Specification/security_features |
| Response codes | https://npidoc.connectips.com/docs/NPI/NPI_Specification/handling_of_response_codes |
| Request to Pay (event / e-mandate) | https://npidoc.connectips.com/docs/NPI/NPI_Specification/request_to_pay |

It is a **member fund-transfer / payout API** for banks, PSPs and corporates connected to NCHL over a layer-2 VPN:

- **Auth:** OAuth 2.0 — `POST /oauth/token` with Basic client credentials and `grant_type=password` (returns a refresh token), then `grant_type=refresh_token` for ~300 s access tokens; resource calls send `Authorization: Bearer`.
- **Endpoints:** `POST /api/postcipsbatch` (real-time connectIPS transfer), `POST /api/postnchlipsbatch` (non-real-time), `/api/getcipstxnbyinstructionid`, `/api/getcipstxnlistbybatchid`, `/api/validatebankaccount`, `/api/account/balance`, bank/branch lists, etc.
- **Body:** `{cipsBatchDetail: {batchId, batchAmount, batchCount, batchCrncy, categoryPurpose, debtorAgent, debtorBranch, debtorName, debtorAccount, ...}, cipsTransactionDetailList: [{instructionId, endToEndId, amount, purpose, creditorAgent, creditorBranch, creditorName, creditorAccount, ...}], token}`.
- **Token:** `base64(SHA256withRSA("batchId,debtorAgent,debtorBranch,debtorAccount,batchAmount,batchCrncy,instructionId,creditorAgent,creditorBranch,creditorAccount,amount,<userId>"))` signed with the member PFX (comma-joined, order differs per spec).
- **Amounts:** NPR with two decimals (BigDecimal), not paisa. Limits: 2 million off-us / 200 million on-us per real-time transaction.
- **Statuses:** `debitStatus` `000` success, `999` timeout, `1000` rejected, `1001` bank unreachable, `ENTR` in progress; `creditStatus` `000`, `999`, `DEFER` = success, `1000` rejected; non-real-time `ACTC/ACSP/ACSC/RJCT`. Technical: `E001` invalid IP, `E003` invalid token, `E004` invalid account, `E007` validation failed, `99` duplicate batch, `E021` timeout, `E999` error.
- "Request to Pay" exists (event-based and e-mandate) but is specified for participants (payer/payee agents), not for merchants, and gives no hosts.

**There is no public "payment/init → hosted page" merchant-collection API in NPI.** Merchant collection on NCHL rails is connectIPS (`connectips.md`) and NEPALPAY QR (`nepalpayqr.md`); both drivers now follow the official documents. If you need payouts/refund-by-transfer, that is a different contract (not `PaymentGateway`) and would be a new driver built on the spec above.

## What this driver does (unverified)

The driver keeps the flow assumed in requirement.md §6.8 — it could not be matched to any NCHL document. Keep it disabled unless NCHL hands you a kit that looks like this, and then point every URL at that kit:

```php
'npi' => [
    // ...
    'endpoint_override' => [
        'init'   => 'https://<host>/<path>/payment/init',
        'status' => 'https://<host>/<path>/payment/status',
    ],
],
```

| Step | Assumption (⚠ all unconfirmed) |
|---|---|
| Init | `POST /api/v1/payment/init`, JSON `{merchantId, appId, appName, referenceId, txnDate (DD-MM-YYYY), txnCurrency, txnAmount (paisa), remarks, particulars, returnUrl, token}` → `{paymentUrl, transactionId, expiresAt?}` |
| Init token | SHA256withRSA over `"MERCHANTID=..,APPID=..,APPNAME=..,REFERENCEID=..,TXNDATE=..,TXNCRNCY=..,TXNAMT=..,REMARKS=..,PARTICULARS=..,TOKEN=TOKEN"` |
| Status | `POST /api/v1/payment/status`, `{merchantId, appId, referenceId, token}` → `{status, statusDesc, transactionId, txnAmount}` |
| Auth | HTTP Basic `app_id:app_password` (official NPI uses OAuth 2.0 Bearer) |
| Hosts | UAT `https://uat.connectips.com/npi`, live `https://npi.connectips.com` |
| Webhook | JSON `{merchantId, appId, referenceId, transactionId, txnAmount, status, statusDesc}`; signature in header `X-NCHL-Signature` (base64 SHA256withRSA over the raw body) or body field `signature` over `"MERCHANTID=..,APPID=..,REFERENCEID=..,TXNAMT=..,STATUS=.."` |
| Amounts | paisa integers |

Credentials: `merchant_id`, `app_id`, `app_name`, `app_password`, `pfx_path`, `pfx_password` (mandatory); `nchl_public_cert`, `return_url`, `webhook_signature_header` (optional). PFX handling as in `connectips.md`.

## Status mapping

| Native | PaymentStatus |
|---|---|
| `SUCCESS`, `COMPLETED` | `Completed` (amount asserted) |
| `FAILED`, `FAILURE` | `Failed` |
| `CANCELLED` | `Cancelled` |
| `PENDING`, `INITIATED`, `PROCESSING` | `Pending` |
| `EXPIRED` | `Expired` |
| `NOT_FOUND` | `NotFound` |
| `ERROR` / unknown | `Ambiguous` (recheck job retries) |

## Webhooks

- `verifyWebhookSignature()` returns `false` whenever `nchl_public_cert` is not configured, so unsigned webhooks are only accepted from `epay.webhooks.ip_allowlist`.
- `handleWebhook()` returns a `PaymentResult` with `verified = <signature valid>`; the webhook controller re-verifies through the status API whenever `verified` is false.
- A missing or unreadable certificate path throws `ConfigurationException`.
