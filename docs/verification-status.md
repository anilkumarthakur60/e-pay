# Verification status against official documentation

Audited October 2026; `hbl`, `nabil` and `hamropay` in December 2026. "Verified" means the endpoint, fields, signature and status contract were confirmed on the provider's own developer portal or by probing its sandbox. "Unverified" means the driver is a best-effort placeholder: set `endpoint_override` and confirm every field with the merchant kit before going live.

| Instance | Provider | Status | Source | What was corrected | Still open |
|---|---|---|---|---|---|
| `esewa` | eSewa ePay v2 | Verified | developer.esewa.com.np/pages/Epay, /pages/Epay-V2, /pages/Test-credentials | Reference charset rule `[A-Za-z0-9-]`; status-API error envelope `{code, error_message}` now raises an exception instead of "ambiguous"; `refId` fallback | The signature example printed in eSewa's docs does not reproduce with the published secret; two official pages disagree on the sandbox host (both answer) and test logins |
| `khalti` | Khalti KPG-2 | Verified | docs.khalti.com/khalti-epayment/, /api/refund/ | Not-found lookups handled regardless of HTTP code; HTTP 400 for Expired / User-cancelled; refund API added | Refund doc omits HTTP method and shows a decimal amount while stating paisa |
| `imepay` | IME Pay web checkout | Verified via official WooCommerce/WHMCS plugins | developer.imepay.com.np (now redirects to docs.khalti.com; plugin zips on GitHub khalti/imepay-dev-docs) | `Module` header is base64; amounts two decimals; checkout is GET `?data=`; callback accepted as flat POST fields or pipe string; Confirm body includes MerchantCode | Confirm endpoint not used by official plugins; response codes 1/2/3 semantics; port 7979 and IP whitelisting required |
| `mypay` | MyPay | Verified | docs.mypay.com.np/merchants, sandbox probed | Rewritten: API_KEY header, JSON body, `use-mypay-payments[-status]` endpoints, Status 1–5 mapping | Status response carries no amount, so amount cannot be asserted against the provider |
| `cellpay` `namastepay` `cgpay` `qpay` `moco` `ipay` | Smaller wallets | Unverified | None public | Headers and docs record contact paths and leads | Entire contract; none of the guessed sandbox hosts resolve |
| `connectips` | connectIPS Gateway | Verified | doc.connectips.com (merchant-interface, payment-validation, txn_details) | PARTICULARS limit 100; validatetxn reads `txnAmt`; merchantId sent as integer; both "ERROR" descriptions treated as not-final | Live hosts differ between public integrations (`login.connectips.com` vs `connectips.com`); no public test credentials |
| `fonepay` | Fonepay redirect + Dynamic QR | Verified by community consensus (no official portal) | Fonepay Java sample, four independent kits, Dynamic QR doc v1.1 | Verification API is XML, not JSON; `PS` accepts true/success/1/yes; uppercase DV; Dynamic QR generate + status added | Whether AMT is sent as `100` or `100.00` |
| `nepalpayqr` | NepalPay QR (NCHL) | Verified | doc.connectips.com NepalPAY-QR section | Rewritten: generateQR body and token string, Basic-auth + RSA-signed confirm-payment webhook with signed reply, merchanttxnreport status, finality rule on debit/credit status | Hosts are placeholders in the doc; merchanttxnreport auth assumed Basic |
| `nicasia` `gibl` `laxmi` | Cybersource Secure Acceptance | Verified | developer.cybersource.com (SA hosted checkout, reason codes, TSS REST, HTTP signature, JWT) | `locale` default `en-us`; Merchant POST URL webhook; refund via REST; JWT auth option; reason-code table completed; TSS response parsing aligned with SDK model | HTTP-signature auth is deprecated by Cybersource in March 2027; switch `rest_auth` to `jwt` before then |
| `nimb` | Cybersource (assumed) | Unconfirmed bank | Integrator claims only | — | Confirm with the bank that it issues Secure Acceptance keys |
| `hbl` | Himalayan Bank (2C2P PACO) | Unconfirmed; built to published documentation | devzone.2c2p.com, two community plugins | New driver; encryption checked against another library and the openssl command | API version (1.0 or 2.0), status letters, notification reply and refund answers with a bank account |
| `nabil` | Nabil Bank ePayment | Unconfirmed | One third-party plugin | New driver | Entire contract; hosts do not answer |
| `hamropay` | Hamro Pay | Unconfirmed | One community package; test hosts answer | Rewritten from guesses to the community contract | Live checkout address, return fields, response fields |
| `sbl` `ebl` | Cybersource (assumed) | Probably not Cybersource | Bank product pages | — | Siddhartha uses the NCHL gateway; no e-commerce gateway found for Everest |
| `nps` | Nepal Payment Solution (OnePG) | Sandbox verified, contract not public | apisandbox.nepalpayment.com probed | Sandbox hosts and endpoint names confirmed; Basic-auth and error envelope confirmed | Live API host does not exist publicly (`NPS_API_BASE`); field names, signature and statuses from the integration guide handed out at onboarding |
| `sct` | SmartChoice Technologies | Unverified | docs.sct.com.np covers only Smart Pay / QR / Switch | Header and docs only | No e-commerce API published; onboarding via acquiring bank |

## Capabilities added during the audit

- Khalti refund.
- Cybersource webhook, refund, JWT auth, card type name.
- Fonepay Dynamic QR generate and status.
- NepalPay QR signed webhook acknowledgement and transaction report.

## Known gaps not implemented

- Cybersource transaction detail lookup and one-click tokens. Void and reversal exist but have not been tried with a bank.
- eSewa token API and optional `properties[...]` fields.
- NepalPay QR websocket status channel.
- NPI payouts (would be a separate, non-checkout driver).
