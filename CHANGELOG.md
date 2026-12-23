# Changelog

## 1.0.0 (unreleased)

- Requires Laravel 12 or later; Laravel 13 supported, Laravel 11 dropped.
- Complete rewrite around a single `PaymentGateway` contract with a driver manager.
- Wallets: eSewa (ePay v2), Khalti (KPG-2), IME Pay, Prabhu Pay, plus CellPay, Namaste Pay, CG Pay, QPay, MyPay, MOCO, Hamro Pay, PayWell, iPay via a shared redirect-wallet base.
- Bank: connectIPS, Fonepay, NCHL NPI, NepalPay QR.
- Cards: Cybersource Secure Acceptance (NIC Asia, Himalayan, Nabil, Global IME, Siddhartha, NIMB, Laxmi Sunrise, Everest), SCT, Nepal Payment Solution.
- `EPay::checkout()` / `EPay::confirm()` high-level API with persistence, forward-only state machine and once-per-transition events.
- Package routes for callback, cancel, webhook and a fake checkout page for local work.
- Recheck job with back-off, `epay:install`, `epay:check`, `epay:drivers`, `epay:recheck` commands.
- `EPay::fake()` test helper.
- Audit against official documentation: eSewa, Khalti, IME Pay, MyPay, connectIPS, Fonepay, NepalPay QR, Cybersource and NPS sandbox corrected to the published contracts.
- Payment safety: callbacks always verify with the provider reference stored at checkout; unverified results never complete a payment; unreachable providers leave the payment open and queue a recheck.
- Rechecks continue through the whole back-off schedule, including after `not_found`, and only scheduled checks use up attempts.
- Refund requests are never retried automatically. Unclear outcomes are stored as `unknown` and block further refunds until `EPay::resolveRefund()`.
- POST callbacks work on Laravel 12 (CSRF exclusion).
- Callbacks, webhooks, rechecks and refunds are refused when the driver's mode differs from the payment's.
- Unverified drivers need `allow_live` for live mode in every environment, including renamed instances and `withCredentials()`. Verification of Cybersource banks is per bank.
- Refunds reported by the provider are recorded, and all refunds appear in the status history.
- Webhooks are stored before processing and can be replayed with `epay:webhook-replay`; queued webhooks keep their signature headers; `EPAY_WEBHOOK_IPS` works for drivers without signatures.
- `epay:prune` follows `EPAY_RETENTION_DAYS` and also clears webhook bodies, refund payloads and contact details in `meta`.
- Payload encryption works on MySQL and PostgreSQL `json` columns.
- `EPay::newReference()`, and reference, amount and currency checks before checkout and QR payments, including Khalti's published limits.
- `DuplicatePayment` fires once. `PaymentUnresolved` and `Transaction::needsReview()` report payments whose automatic checks ran out.
- Simultaneous requests: one history row per change, and a repeated reference always gives `ReferenceAlreadyUsedException`.
- `epay:check` recognises every published test credential, and finds key files in public storage.
- `GatewayContract` replaces `PaymentGatewayContract` and runs against every driver.
- The QR page shows the code (new dependency: `bacon/bacon-qr-code`).
- Customer email, phone and wallet fields are masked whatever the provider's key style.
- Khalti refund API (`SupportsRefund`).
- Cybersource: Merchant POST URL webhook (`SupportsWebhook`), refund via REST (`SupportsRefund`), JWT shared-secret auth (`rest_auth=jwt`), `locale` default changed from `en` to `en-us` (changes the signed form).
- Fonepay Dynamic QR (`SupportsQr`) with separate `qr_username` / `qr_password`.
- NepalPay QR rewritten to NCHL's published generateQR / confirm-payment webhook / merchanttxnreport contract with its own credential block.
- NCHL NPI driver kept as an unverified placeholder: the public NPI product is a payout API, not a merchant checkout.
