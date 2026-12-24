# e-pay — Requirements and Roadmap

One Laravel package for accepting payments through every merchant checkout channel in Nepal: wallets, bank accounts, QR and cards.

| | |
|---|---|
| Package | `anil/e-pay` |
| Namespace | `Anil\EPay` |
| Status | 1.0.0, unreleased |
| Supports | Laravel 12 and later, PHP 8.2+ (Laravel 13 needs PHP 8.3+) |
| Last reviewed | 2026-12-22 |

This is the single source for scope, requirements and remaining work. Provider contracts live in `docs/providers/`, and how each was checked is in `docs/verification-status.md`.

**Contents:** [1 Scope](#1-scope) · [2 Rules that must always hold](#2-rules-that-must-always-hold) · [3 Provider coverage](#3-provider-coverage) · [4 Phase overview](#4-phase-overview) · [5 Phased checklist](#5-phased-checklist) · [6 Provider requirements](#6-provider-requirements) · [7 Release gates](#7-release-gates) · [8 Open decisions](#8-open-decisions)

### How to read the checklist

- `[x]` is in the code today. `[ ]` is not finished; "Partial" says what exists.
- **P0** blocks 1.0. **P1** is planned for 1.0. **P2** can follow later.
- **Bug** is wrong behaviour now, **Feature** is new, **Improve** makes existing work better.
- "Reproduced" means the bug was triggered in a test run against this code on 2026-12-22. Other bugs were found by reading the code.
- IDs such as `1.2.3` are stable. Use them in commits and issues, and add new items at the end of a sub-phase.

---

## 1. Scope

### Goals

1. One flow for every provider: `initiate → redirect → callback → verify`.
2. Changing provider is a one-line change for the application.
3. Only a server-side check, or a signed provider message, can mark a payment paid.
4. A payment is still reconciled when the customer closes the browser.
5. A new provider needs one driver class and one config block.
6. Applications can test every payment outcome without a real provider.

### Out of scope

- Storing card numbers or CVV. Card entry always happens on a provider-hosted page.
- Payouts and transfers, including NCHL NPI. These belong in a separate package.
- Mobile SDK wrappers.
- Acting as a wallet, holding balances or settling funds.
- Recurring billing, until a provider in Nepal documents support for it.

---

## 2. Rules that must always hold

Every change is reviewed against these. Items in the last column are where the code breaks the rule today.

| # | Rule | Open items |
|---|---|---|
| R1 | A paid transaction never returns to an unpaid state | 1.1.1 |
| R2 | An unauthenticated request can never decide a final status | 1.2.1, 1.2.2 |
| R3 | Only the driver that started a payment can finish it | 1.2.3 |
| R4 | The paid amount and currency match the stored transaction | 1.4.1, 1.4.2 |
| R5 | A confirmed payment is never silently ignored | 1.3.1, 1.5.3 |
| R6 | Each outcome fires its event once, even with simultaneous requests | 1.3.2 |
| R7 | Secrets never reach logs, exceptions or stored payloads | 1.7.1 |
| R8 | Money is an integer in paisa; decimals exist only at the provider boundary | 1.4.3 |
| R9 | Test drivers and sandbox credentials cannot complete a live payment | 1.2.3, 1.2.4 |

---

## 3. Provider coverage

The baseline is Nepal Rastra Bank's [list of licensed operators and service providers](https://www.nrb.org.np/psd/licensed-list-of-payment-system-operator-pso-and-payment-service-provider-psp-9/) as of 2083/03/32 (mid-July 2026): 8 operators and 19 wallets. A licence does not mean the company offers a public web checkout, so each gap starts with that question.

**Contract status:** *Confirmed* means checked against official documentation, an official plugin or the sandbox. *Community* means several independent kits agree. *Unconfirmed* means endpoints and fields are assumptions and must not be used live.

### 3.1 Wallets

| Wallet | On NRB list | Driver | Contract | Work |
|---|---|---|---|---|
| eSewa | Yes | `esewa` | Confirmed | 3.1 |
| Khalti | Yes (IME Khalti Ltd.) | `khalti` | Confirmed | 3.1 |
| IME Pay | Merged into IME Khalti | `imepay` | Confirmed from official plugins | 3.1.4 |
| MyPay | Yes | `mypay` | Confirmed | 3.1 |
| CellPay | Yes | `cellpay` | Unconfirmed | 3.3 |
| CG Pay | Yes | `cgpay` | Unconfirmed | 3.3 |
| QPay | Yes | `qpay` | Unconfirmed | 3.3 |
| MOCO | Yes | `moco` | Unconfirmed | 3.3 |
| Hamro Pay | Yes | `hamropay` | Unconfirmed; one community package | 3.3.2 |
| iPay | Yes | `ipay` | Unconfirmed | 3.3 |
| Namaste Pay | Yes | `namastepay` | Unconfirmed | 3.3 |
| Prabhu Pay | **Licence not renewed** (October 2025) | Removed | — | 3.3.8 |
| PayWell | **Not listed** | Removed | — | 3.3.9 |
| Moru, Nimbuzz Pay, Dpaisa, YOApp, Yatra Card, DigiPay, iCash, N-Cash, City Pay | Yes | **None** | — | 3.4 |

### 3.2 Banks, QR and operators

| Channel | Operator | Driver | Contract | Work |
|---|---|---|---|---|
| connectIPS | Nepal Clearing House (NCHL) | `connectips` | Confirmed | 3.1 |
| NepalPay QR | NCHL | `nepalpayqr` | Confirmed; hosts and one auth detail open | 3.1 |
| NPI | NCHL | None | Not a merchant checkout product; driver removed | — |
| Fonepay redirect and dynamic QR | Fonepay Payment Service | `fonepay` | Community | 3.1 |
| NPS (OnePG) | Nepal Payment Solution | `nps` | Sandbox confirmed; live host and fields open | 3.1 |
| SCT | SmartChoice Technologies | `sct` | Unconfirmed | 3.3.10 |
| Gateway Payment Service | Gate Way Payment Service | **None** | — | 3.4.10 |

Visa, Mastercard and UnionPay are also licensed operators. They are reached through the bank gateways below, not directly.

### 3.3 Card gateways

| Bank | Instance | Finding | Work |
|---|---|---|---|
| NIC Asia, Global IME, Laxmi Sunrise | `nicasia` `gibl` `laxmi` | Cybersource Secure Acceptance, confirmed | 3.2 |
| Nepal Investment Mega | `nimb` | Cybersource assumed from integrator claims | 3.2.4 |
| Himalayan | `hbl` | 2C2P PACO; driver built to 2C2P's published documentation | 3.2.5 |
| Nabil | `nabil` | Own ePayment page; driver from a third-party plugin | 3.2.6 |
| Siddhartha | `sbl` | Appears to have moved to the NCHL gateway | 3.2.7 |
| Everest | `ebl` | No e-commerce gateway found | 3.2.8 |
| Machhapuchchhre | None | GetPay, by Citytech with NCHL | 3.2.7 |
| The other nine, and Nepal SBI | None | No card checkout found: [list](docs/providers/cybersource-banks.md#other-banks) | 3.2.10 |
| NMB | None | [Launched a card gateway with NCHL](https://www.sharesansar.com/index.php/newsdetail/nmb-bank-launches-secure-online-payment-gateway-to-boost-e-commerce-in-nepal-2025-12-01) | 3.2.7 |

---

## 4. Phase overview

| Phase | Outcome | Depends on | Release |
|---|---|---|---|
| [0 Foundation](#phase-0--foundation-done) | Drivers, manager, storage and commands exist | — | Done |
| [1 Payment safety](#phase-1--payment-safety) | No request, race or retry can lose or fake a payment | 0 | 1.0 |
| [2 Data, refunds and QR](#phase-2--data-refunds-and-qr) | Every payment, refund and QR is recorded | 1 | 1.0 |
| [3 Provider coverage](#phase-3--provider-coverage) | Each driver is certified, or clearly marked as not | 1; refund work needs 2 | 3.1 and 3.2.1 in 1.0; the rest as provider kits arrive |
| [4 Extensibility and developer experience](#phase-4--extensibility-and-developer-experience) | New providers plug in without editing the package | 1 | 4.1 in 1.0 |
| [5 Quality and compatibility](#phase-5--quality-and-compatibility) | Every change is tested on supported versions | Starts alongside 1 | 1.0 |
| [6 Documentation and release](#phase-6--documentation-and-release) | 1.0 is on Packagist | 1, 2, 5 | 1.0 |
| [7 Operations](#phase-7--operations-after-10) | Reconciliation, reporting and interface components | 6 | 1.x |

**Two outside constraints**

- Cybersource documentation marks [HTTP Signature authentication as deprecating in March 2027](https://docs.cas.visaacceptance.com/docs/cybs/en-us/platform/developer/all/rest/rest-getting-started/restgs-http-message-intro.md), and [another copy says September 2026](https://partners.cas.visaacceptance.com/docs/cybs/en-us/platform/developer/all/rest/rest-getting-started/restgs-http-message-intro.md). See 3.2.1.
- Unconfirmed drivers need merchant kits from the providers. Request those early, because the wait is outside your control.

---

## 5. Phased checklist

### Phase 0 — Foundation (done)

#### 0.1 Core

- [x] 0.1.1 `PaymentGateway` contract, with optional contracts for refund, webhook, QR and instruments
- [x] 0.1.2 Manager, facade, named instances and `extend()`
- [x] 0.1.3 DTOs, status and capability enums, exceptions
- [x] 0.1.4 Sandbox and live endpoints fixed per driver, with `endpoint_override`
- [x] 0.1.5 HMAC, RSA and Cybersource signing

#### 0.2 Payment flow

- [x] 0.2.1 `checkout()` and `confirm()`
- [x] 0.2.2 Callback, cancel, webhook and fake checkout routes, with rate limiting
- [x] 0.2.3 Stored transactions, forward-only statuses and payment events
- [x] 0.2.4 Recheck job and command

#### 0.3 Drivers and tools

- [x] 0.3.1 20 provider implementations, plus `fake` and `log`
- [x] 0.3.2 Refund calls for Khalti and Cybersource
- [x] 0.3.3 QR generation for Fonepay and NepalPay QR
- [x] 0.3.4 Webhooks for Cybersource, NepalPay QR and NPI
- [x] 0.3.5 `epay:install`, `epay:check`, `epay:drivers`, `epay:recheck`
- [x] 0.3.6 `EPay::fake()` and assertions
- [x] 0.3.7 495 passing tests; PHPStan level 5 clean

---

### Phase 1 — Payment safety

**Goal:** no request, race or retry can lose a payment or fake one. Do this phase first. Each fix starts with a failing test.

#### 1.1 References and attempts

- [x] 1.1.1 **P0 Bug** — Starting a payment with an existing reference resets a paid transaction to `initiated` and replaces its provider reference. *Reproduced.* Reject a reused reference with a clear exception; never overwrite.
- [x] 1.1.2 **P0 Improve** — Save the transaction before calling the provider, then add the provider reference. Today a database failure after the call leaves a live payment link with no record.
- [x] 1.1.3 **P0 Feature** — Support several attempts per order: one row and one new reference per attempt, linked through `payable`.
- [x] 1.1.4 **P1 Feature** — Handle two successful attempts for one order: keep both and fire a duplicate-payment event so the application can refund one.
- [x] 1.1.5 **P1 Improve** — Generate and validate references against the chosen driver's limits before any request (connectIPS 20, Fonepay 25, MyPay at least 6, eSewa no underscore).
- [x] 1.1.6 **P1 Bug** — Store `payable_type` with `getMorphClass()` so applications using a morph map can load the relation.

#### 1.2 Callbacks

- [x] 1.2.1 **P0 Bug** — Anyone who knows a reference can open the cancel URL and permanently cancel a payment, even if it is then paid. *Reproduced.* Verify with the provider first; if it cannot confirm, leave the payment pending.
- [x] 1.2.2 **P0 Bug** — A forged callback with a bad signature permanently fails a real payment. *Reproduced.* Reject and log it without changing the transaction.
- [x] 1.2.3 **P0 Bug** — A callback for one driver can complete a transaction started with another. *Reproduced:* a Khalti transaction was completed through the `fake` callback. Require the route, webhook and `confirm()` driver to match the stored driver and mode.
- [x] 1.2.4 **P0 Bug** — The fake driver's callback route still works in production; only its checkout page is blocked. *Reproduced.* Refuse the `fake` and `log` drivers in production unless explicitly allowed.
- [x] 1.2.5 **P0 Bug** — A callback with an unknown reference creates a transaction with amount 0. *Reproduced.* Log it and create nothing.
- [x] 1.2.6 **P1 Improve** — If verification fails because the provider is down, keep the payment pending and queue a recheck. Today the error is reported and nothing is scheduled.

#### 1.3 Statuses and simultaneous requests

- [x] 1.3.1 **P0 Bug** — `cancelled`, `failed` and `expired` can never become `completed`, so a late confirmed payment is ignored. Allow that move only for a verified result with a matching amount.
- [x] 1.3.2 **P0 Bug** — Results are saved without a lock, so a callback, webhook and recheck arriving together can each fire `PaymentSucceeded`. Lock the row, re-read it, and fire events after commit.
- [x] 1.3.3 **P1 Improve** — `confirm()` on a completed transaction returns the stored result without another provider call, with an option to force a refresh.
- [x] 1.3.4 **P1 Feature** — Keep a history of status changes with source (callback, webhook, recheck, manual) and time.
- [x] 1.3.5 **P1 Bug** — The recheck job defines a unique ID but does not implement `ShouldBeUnique`, so duplicate jobs can run.

#### 1.4 Amounts

- [x] 1.4.1 **P0 Bug** — A verified result is saved without comparing its amount. *Reproduced:* a Rs 100 transaction was completed by a verified Rs 1 result. Signed webhooks follow this path. Check amount and currency in the recorder, for every source.
- [x] 1.4.2 **P0 Improve** — MyPay status and Fonepay QR status return no amount. Mark such results as "amount not confirmed by provider" and document the risk.
- [x] 1.4.3 **P1 Improve** — Convert rupee strings to paisa without floats, and reject more than two decimals instead of rounding.
- [x] 1.4.4 **P1 Feature** — Validate each provider's minimum, maximum and supported currencies before redirecting.

#### 1.5 Rechecks

- [x] 1.5.1 **P0 Bug** — Automatic rechecks stop after the first pending result, although the README promises six. *Reproduced.* Queue the next one after every unresolved result.
- [x] 1.5.2 **P0 Improve** — Schedule a recheck when a payment starts. Today a payment whose customer never returns is found only if the application schedules `epay:recheck`.
- [x] 1.5.3 **P0 Bug** — `not_found` ends rechecking, although a provider may return it before the customer has paid. Keep checking until the payment expires.
- [x] 1.5.4 **P1 Improve** — Running out of rechecks is recorded as a *verified* expiry. Record it as unresolved, and report it for manual review.
- [x] 1.5.5 **P1 Improve** — Set recheck timing per driver, using `expires_at` where the provider returns one.

#### 1.6 Webhooks

- [x] 1.6.1 **P0 Bug** — An allowlisted IP address bypasses a *failed* signature check, even for providers that sign. Use the allowlist only for drivers without signatures.
- [x] 1.6.2 **P1 Bug** — Webhooks share the limit of 60 requests a minute per IP. A provider sending from one address could be blocked. Give webhooks a separate, higher limit.
- [x] 1.6.3 **P1 Feature** — Store each webhook once with its raw body and outcome, acknowledge repeats, and allow replay.
- [x] 1.6.4 **P1 Improve** — Process webhooks on a queue where the provider does not need the result in the response.
- [x] 1.6.5 **P2 Improve** — Support IPv6 ranges in the allowlist.

#### 1.7 Secrets and personal data

- [x] 1.7.1 **P0 Improve** — Non-JSON provider responses are logged, and raw responses are attached to exceptions, without redaction. Redact both.
- [x] 1.7.2 **P1 Improve** — Mask customer email, phone and wallet ID in logs.
- [x] 1.7.3 **P1 Improve** — `epay:check` fails when a key file is readable by other users or sits under `public/`, or when a published test credential is used in live mode.
- [x] 1.7.4 **P1 Improve** — Stop tracking the empty `.env`. It is in `.gitignore` but still in git, so real credentials added there could be committed.

**Phase 1 is done when** every reproduced bug has a regression test, and forged, repeated, reordered and simultaneous callbacks cannot change a correct outcome.

---

### Phase 2 — Data, refunds and QR

**Goal:** the database explains every payment without reading provider dashboards.

#### 2.1 Schema

- [x] 2.1.1 `mode`, `expires_at` and `refunded_amount` on transactions
- [x] 2.1.2 `epay_refunds` table
- [x] 2.1.3 Long text allowed for descriptions and failure reasons
- [x] 2.1.4 Integer, UUID or ULID keys for `payable`
- [x] 2.1.5 Combined index for rechecks
- [ ] 2.1.6 **P0 Improve** — Run migrations up and down on real MySQL, MariaDB and PostgreSQL. *MySQL 9.6 passes; MariaDB and PostgreSQL are written as CI jobs but have not run.*
- [x] 2.1.7 **P1 Feature** — Tables for status history (1.3.4) and webhooks (1.6.3).

#### 2.2 Use the new columns

- [x] 2.2.1 **P0 Feature** — Save `mode` at checkout and use it for every later check.
- [x] 2.2.2 **P0 Feature** — Save `expires_at` when the provider returns it.
- [x] 2.2.3 **P1 Feature** — Save the provider's settlement transaction ID separately from its lookup key. Khalti and IME Pay use different values for each, and support staff need both.
- [x] 2.2.4 **P1 Feature** — Save the instrument used (wallet, bank or card brand) when known.

#### 2.3 Refunds

- [x] 2.3.1 **P0 Feature** — `Refund` model, status enum and `Transaction::refunds()`.
- [x] 2.3.2 **P0 Feature** — `EPay::refund($reference, $amount, $reason)`: check the driver supports it, save the request, call the provider, save the result.
- [x] 2.3.3 **P0 Feature** — Lock the transaction and reject refunds above the remaining balance.
- [x] 2.3.4 **P0 Bug** — `RefundProcessed` is documented but never fired. Fire it on success, and add `RefundFailed`.
- [x] 2.3.5 **P0 Improve** — Treat a timeout as unknown, not failed, so a retry cannot refund twice.
- [x] 2.3.6 **P1 Feature** — Record manual refunds made in a provider dashboard, for drivers without a refund API.
- [x] 2.3.7 **P1 Feature** — Detect refunds reported by provider status checks, such as eSewa's full and partial refund statuses.
- [x] 2.3.8 **P1 Feature** — `epay:refund` command with confirmation.

#### 2.4 QR payments

- [x] 2.4.1 **P0 Feature** — `EPay::qr()` that generates a QR and records the transaction. Calling `generateQr()` directly records nothing.
- [x] 2.4.2 **P1 Feature** — Status endpoint an application page can poll without exposing payment details.
- [x] 2.4.3 **P1 Feature** — Blade QR page with amount, countdown and automatic redirect.
- [ ] 2.4.4 **P2 Feature** — Fonepay and NepalPay QR websocket status. *Fonepay done. NepalPay needs NCHL's websocket page, which blocks automated readers.*

#### 2.5 Retention

- [x] 2.5.1 **P1 Feature** — `epay:prune` to clear stored payloads and customer details after a set period, while keeping the financial record.
- [x] 2.5.2 **P1 Feature** — Optional encryption for customer and payload columns.

**Phase 2 is done when** full, partial, repeated and timed-out refunds are tested, and the total refunded can never exceed the amount paid.

---

### Phase 3 — Provider coverage

**Goal:** every driver is either certified against the provider or clearly marked as not ready.

**Certification checklist, applied to each driver**

1. Contract confirmed from an official document or merchant kit, with source and date recorded.
2. Success, failure, cancel, expiry and unknown reference tested in the sandbox.
3. Signature checked against a real provider payload.
4. Status, amount, fee and currency confirmed.
5. Refund and webhook tested, where offered.
6. Sanitised responses saved as test fixtures.
7. One small live payment verified and, where possible, refunded.

#### 3.1 Certify confirmed drivers

- [ ] 3.1.1 **P0** — eSewa. Resolve which sandbox host is current; the published signature example does not reproduce.
- [ ] 3.1.2 **P0** — Khalti, including the refund method and amount unit, which its documentation leaves unclear.
- [ ] 3.1.3 **P0** — connectIPS. Confirm the live host, since public integrations disagree.
- [ ] 3.1.4 **P0** — IME Pay. Ask IME Khalti whether the separate merchant API continues after the merger, then keep, redirect or retire the driver.
- [ ] 3.1.5 **P0** — Fonepay. Confirm the amount format, and get an official document to replace community sources.
- [ ] 3.1.6 **P1** — MyPay.
- [ ] 3.1.7 **P1** — NepalPay QR. Confirm the hosts and the report endpoint's authentication.
- [ ] 3.1.8 **P1** — NPS. Get the live host, field names and statuses from the onboarding kit.

#### 3.2 Card gateways

- [x] 3.2.1 **P0 Improve** — Make JWT the default for Cybersource REST calls before HTTP Signature is withdrawn. Partial: `rest_auth=jwt` exists.
- [ ] 3.2.2 **P1** — Certify NIC Asia, Global IME and Laxmi Sunrise.
- [x] 3.2.3 **P1 Feature** — Cybersource transaction lookup, void and authorisation reversal. Built to the published format; trying it with a bank belongs to 3.2.2.
- [ ] 3.2.4 **P1** — Confirm with NIMB that it issues Secure Acceptance keys.
- [ ] 3.2.5 **P1 Feature** — Himalayan Bank driver, from its merchant kit. *Built to 2C2P's published documentation; compare with the kit and try it with the bank.*
- [ ] 3.2.6 **P1 Feature** — Nabil Bank driver, from its merchant kit. *Built from a third-party plugin; needs the kit.*
- [ ] 3.2.7 **P1 Feature** — NCHL card gateway driver, covering NMB and, if confirmed, Siddhartha. *NCHL publishes no documentation; needs its kit.*
- [x] 3.2.8 **P0 Improve** — Until confirmed, mark `hbl`, `nabil`, `sbl`, `ebl` and `nimb` as unverified. They currently show as ready because verification is recorded for Cybersource, not per bank.
- [x] 3.2.9 **P2 Feature** — Card payments in currencies other than NPR, where the bank allows it.
- [x] 3.2.10 **P2** — Survey the remaining commercial banks for e-commerce card gateways. *December 2026, from public sources only: [results](docs/providers/cybersource-banks.md#other-banks).*

#### 3.3 Confirm or remove unconfirmed drivers

- [x] 3.3.1 **P0 Improve** — Refuse live mode for unconfirmed drivers unless the application explicitly opts in.
- [ ] 3.3.2 **P1** — Hamro Pay. *Driver rewritten to the community-documented API; needs confirmation and the live checkout address.*
- [ ] 3.3.3 **P1** — Namaste Pay
- [ ] 3.3.4 **P1** — CellPay
- [ ] 3.3.5 **P1** — CG Pay
- [ ] 3.3.6 **P2** — QPay
- [ ] 3.3.7 **P2** — MOCO and iPay
- [x] 3.3.8 **P1** — Prabhu Pay: removed. NRB [refused to renew its licence](https://ictframe.com/?p=95970) in October 2025.
- [x] 3.3.9 **P1** — PayWell: removed. Not on the NRB list, and its hosts do not resolve.
- [ ] 3.3.10 **P1** — SCT: confirm it offers e-commerce checkout and obtain the kit.
- [x] 3.3.11 **P0 Improve** — Remove the `npi` checkout driver. The public NPI product is for transfers and payouts.

#### 3.4 Providers with no driver

For each: ask whether it offers web checkout, request the kit, then build or record "no merchant checkout".

- [ ] 3.4.1 **P1** — Moru
- [ ] 3.4.2 **P1** — City Pay (merged with Chhito Paisa in April 2026)
- [ ] 3.4.3 **P1** — DigiPay
- [ ] 3.4.4 **P2** — N-Cash
- [ ] 3.4.5 **P2** — iCash
- [ ] 3.4.6 **P2** — Dpaisa
- [ ] 3.4.7 **P2** — Nimbuzz Pay
- [ ] 3.4.8 **P2** — YOApp
- [ ] 3.4.9 **P2** — Yatra Card
- [ ] 3.4.10 **P1** — Gateway Payment Service
- [x] 3.4.11 **P2** — Compare coverage with the NRB list every six months. *Done December 2026 against the July 2026 list, the newest found. Next: June 2027.*

**Phase 3 is done when** every licensed provider is certified, waiting on a named contact, or recorded as having no merchant checkout.

---

### Phase 4 — Extensibility and developer experience

#### 4.1 Open the provider model (before 1.0, because it changes the contract)

- [x] 4.1.1 **P0 Bug** — `extend()` accepts custom drivers, but `name()` must return the package's fixed `Provider` enum, so a new provider cannot identify itself. Use a string key and keep the enum for built-in providers.
- [x] 4.1.2 **P0 Improve** — Move label, channel and verification status from the enum to driver metadata, set per instance.
- [x] 4.1.3 **P1 Feature** — Publish a reusable contract test suite that any driver can run.
- [x] 4.1.4 **P1 Improve** — Make capabilities the single source for `supports()` and `epay:drivers`, which currently work differently.

#### 4.2 Application tools

- [x] 4.2.1 **P1 Feature** — `EPay::available($amount)`: configured drivers usable for an amount, with label, channel and logo.
- [x] 4.2.2 **P1 Feature** — Blade payment method selector, accessible and publishable.
- [x] 4.2.3 **P1 Feature** — `HasPayments` trait for orders: `payments()`, `latestPayment()`, `isPaid()`.
- [x] 4.2.4 **P1 Feature** — Test helpers for refunds, webhooks and late payments.
- [x] 4.2.5 **P1 Feature** — English and Nepali translations for pages and messages.
- [x] 4.2.6 **P2 Feature** — `epay:make-driver` generator.
- [x] 4.2.7 **P2 Feature** — JSON checkout response for single-page and mobile front ends.
- [x] 4.2.8 **P2 Feature** — Runtime credentials for multi-merchant applications, without sharing cached driver instances.

#### 4.3 Commands

- [x] 4.3.1 **P1 Feature** — `epay:check --ping` to test reachability and authentication without creating a payment.
- [x] 4.3.2 **P1 Feature** — `epay:status {reference}` to show the transaction, its history and the provider's current answer.

**Phase 4 is done when** an external package can add a provider and pass the contract tests without editing e-pay.

---

### Phase 5 — Quality and compatibility

#### 5.1 Supported versions

- [x] 5.1.1 **P0 Feature** — Support Laravel 13, the [current release](https://laravel.com/docs/13.x/releases). It needs PHP 8.3 or later.
- [x] 5.1.2 **P0 Improve** — Require Laravel 12 or later. Laravel 11 is dropped; its security support ended in March 2026.
- [ ] 5.1.3 **P1 Improve** — Test on PHP 8.2 to 8.5 where the Laravel version allows it. *CI matrix written; not run yet.*

#### 5.2 Tests

- [x] 5.2.1 **P0 Feature** — Regression tests for every Phase 1 bug. Checked by putting each bug back and confirming a test fails.
- [x] 5.2.2 **P0 Feature** — Simultaneous callback, webhook and recheck tests on a real database.
- [x] 5.2.3 **P0 Feature** — Shared contract test for all drivers.
- [x] 5.2.4 **P1 Feature** — Opt-in sandbox suite using credentials from the environment.
- [x] 5.2.5 **P1 Improve** — Measure coverage, then require 90% for drivers, signers and the recorder.
- [x] 5.2.6 **P1 Feature** — Test a clean install in a new Laravel application.

#### 5.3 Automation

- [ ] 5.3.1 **P0 Feature** — Continuous integration for tests, Pint, PHPStan and `composer validate`, across supported versions. *Written; GitHub Actions is not enabled, so it has not run.*
- [ ] 5.3.2 **P0 Feature** — Database jobs for MySQL, MariaDB and PostgreSQL. *Written; not run yet.*
- [x] 5.3.3 **P1 Improve** — Raise PHPStan from level 5 to 8. Array contents stay untyped, because provider payloads have no fixed shape.
- [ ] 5.3.4 **P1 Feature** — Dependency and secret scanning. *Written; both scans pass locally.*
- [ ] 5.3.5 **P2 Feature** — Scheduled sandbox check that reports provider changes. *Written; not run yet.*

**Phase 5 is done when** every pull request is checked on all supported Laravel, PHP and database versions.

---

### Phase 6 — Documentation and release

#### 6.1 Documentation

- [x] 6.1.1 **P0 Improve** — Correct the README where it overstates current behaviour: automatic rechecks, refund events, and the security model.
- [x] 6.1.2 **P0 Feature** — Production checklist: queue worker, scheduler, HTTPS, webhook URLs, keys and live mode.
- [x] 6.1.3 **P0 Feature** — Public support table: provider, certification status, refunds, webhooks, last checked.
- [x] 6.1.4 **P1 Feature** — Guides for retries, refunds, QR, webhooks and custom drivers.
- [x] 6.1.5 **P1 Feature** — Troubleshooting guide by symptom.
- [x] 6.1.6 **P1 Feature** — Small example application with an order, retry and refund.
- [x] 6.1.7 **P2 Feature** — Quick start in Nepali.

#### 6.2 Project files

- [x] 6.2.1 **P0 Feature** — `SECURITY.md` with a private reporting address and supported versions.
- [x] 6.2.2 **P1 Feature** — `CONTRIBUTING.md`, issue templates and a new-provider template.
- [x] 6.2.3 **P1 Improve** — `.gitattributes`, so tests and internal documents are left out of the Composer download.

#### 6.3 Release

- [x] 6.3.1 **P0** — Confirm the package name is available on Packagist.
- [ ] 6.3.2 **P0** — Publish a beta and complete real payments in at least one application.
- [ ] 6.3.3 **P0** — Security review of callbacks, webhooks, refunds and signing by someone who did not write them.
- [ ] 6.3.4 **P0** — Pass every gate in section 7, then tag 1.0.0.
- [x] 6.3.5 **P1** — Versioning policy: semantic versions, and how provider-forced changes are handled.

---

### Phase 7 — Operations (after 1.0)

#### 7.1 Reconciliation

- [x] 7.1.1 **P1 Feature** — Compare stored payments with provider reports or settlement files. The column layout is set by you; no provider publishes one, so none has been tried with a real file.
- [x] 7.1.2 **P1 Feature** — Report missing, duplicate and mismatched payments.
- [x] 7.1.3 **P2 Feature** — Record settlement date, fees and net amount.

#### 7.2 Monitoring

- [x] 7.2.1 **P1 Feature** — Events for provider errors, rejected callbacks and unresolved payments.
- [x] 7.2.2 **P1 Feature** — `epay:report` for success rate, pending age and failures by provider.
- [x] 7.2.3 **P2 Feature** — Temporarily hide a provider from the selector after repeated failures.

#### 7.3 Integrations

- [ ] 7.3.1 **P2 Feature** — Admin panel package for transactions and refunds.
- [x] 7.3.2 **P2 Feature** — Livewire and Inertia examples.
- [x] 7.3.3 **P2 Feature** — Shareable payment links.
- [x] 7.3.4 **P2 Feature** — CSV export using Bikram Sambat and Gregorian dates. Bikram Sambat 2070 to 2086.

---

## 6. Provider requirements

Section numbers are referenced from the source code, so keep them. Where this section and `docs/providers/` differ, the provider document wins.

### 6.1 eSewa

Form POST checkout with HMAC-SHA256. Amounts in rupees. References allow letters, digits and hyphens. The signed callback is followed by a status check. No refund API in the driver. See [esewa.md](docs/providers/esewa.md).

### 6.2 Khalti

REST checkout. Amounts in paisa. The callback is unsigned, so lookup by `pidx` is mandatory and `pidx` must be saved at checkout. Refunds use the transaction ID, not `pidx`. See [khalti.md](docs/providers/khalti.md).

### 6.3 IME Pay

Token, redirect, confirm and recheck. Amounts in rupees. Payments may be reversed if confirmation is missed. See [imepay.md](docs/providers/imepay.md) and item 3.1.4.

### 6.4 Prabhu Pay

Removed; see item 3.3.8.

### 6.5 Smaller wallets

MyPay has its own confirmed driver: [mypay.md](docs/providers/mypay.md). CellPay, Namaste Pay, CG Pay, QPay, MOCO and iPay share `AbstractRedirectWalletDriver` with assumed endpoints and fields: [other-wallets.md](docs/providers/other-wallets.md). Replace the assumptions from each merchant kit; do not go live on them. Hamro Pay follows a community package: [hamropay.md](docs/providers/hamropay.md).

### 6.6 connectIPS

RSA-signed form POST. Amounts in paisa. Transaction ID up to 20 characters. The callback carries no status, and validation needs the original amount. See [connectips.md](docs/providers/connectips.md).

### 6.7 Fonepay

HMAC-SHA512 redirect and dynamic QR. Amounts in rupees. Reference up to 25 characters. Verification returns XML. See [fonepay.md](docs/providers/fonepay.md).

### 6.8 NPI and NepalPay QR

NepalPay QR has signed webhooks and a transaction report: [nepalpayqr.md](docs/providers/nepalpayqr.md). NPI is not a checkout product: [npi.md](docs/providers/npi.md).

### 6.9 Cybersource Secure Acceptance

Hosted checkout with HMAC-SHA256 over the named fields. The signed response can be trusted once its signature and amount are checked. REST credentials add lookup and refunds. See [cybersource-banks.md](docs/providers/cybersource-banks.md).

Himalayan Bank and Nabil Bank use their own gateways: [himalayan-bank.md](docs/providers/himalayan-bank.md), [nabil-bank.md](docs/providers/nabil-bank.md).

### 6.10 SmartChoice Technologies (SCT)

- **Initiate** form POST to SCT hosted page ⚠ with `merchant_id`, `order_id`, `amount` (paisa), `return_url`, `checksum` = HMAC-SHA256.
- **Callback** signed return with `txn_id`, `status`, `checksum`.
- **Verify** `POST status` ⚠ `{merchant_id, order_id, checksum}`.
- **Mapping**: `SUCCESS` → COMPLETED, `FAILED` → FAILED, `PENDING` → PENDING.

Exact endpoints to be confirmed from SCT merchant onboarding kit.

### 6.11 Nepal Payment Solution (NPS)

| | Sandbox | Live |
|---|---|---|
| Base | `https://apisandbox.nepalpayment.com/` ⚠ | `https://api.nepalpayment.com/` ⚠ |
| Gateway | `https://gatewaysandbox.nepalpayment.com/Payment/Index` ⚠ | `https://gateway.nepalpayment.com/Payment/Index` ⚠ |

All API calls: Basic auth (`api_username:api_password`), body includes `Signature` = hex(HMAC-SHA512(concatenated values of all other fields sorted by key, secret_key)).

1. **GetServiceCharge** `POST GetServiceCharge {MerchantId, MerchantName, Amount, InstrumentCode?}` (optional, for displaying fee).
2. **GetProcessId** `POST GetProcessId {MerchantId, MerchantName, Amount, MerchantTxnId}` → `{data:{ProcessId}}`.
3. **Redirect** form POST to Gateway with `MerchantId, MerchantName, Amount, MerchantTxnId, ProcessId, TransactionRemarks, InstrumentCode?, ResponseUrl, Signature`.
4. **Callback** `GET ResponseUrl?MerchantTxnId=&GatewayTxnId=`.
5. **Verify** `POST CheckTransactionStatus {MerchantId, MerchantName, MerchantTxnId}` → `{data:{Status, GatewayReferenceNo, Amount, Instrument}}`.

**Mapping**: `Success` → COMPLETED, `Pending` → PENDING, `Fail` → FAILED, `Cancel` → CANCELLED.

NPS also exposes `GetPaymentInstrumentDetails` listing wallets, banks, and cards; package exposes this as `EPay::driver('nps')->instruments()` so apps can show a selector.

> 6.10 and 6.11 keep the original assumptions in full because the drivers were written from them. Items marked ⚠ need the merchant kit. See [sct.md](docs/providers/sct.md) and [nps.md](docs/providers/nps.md).

### 6.12 Fake and log drivers

For tests and local work only. They must be impossible to use for a production payment (1.2.4).

---

## 7. Release gates

1.0.0 is tagged only when all of these are true.

- [ ] Every P0 item is complete, or has a written decision to defer it.
- [x] Every rule in section 2 has at least one automated test.
- [ ] eSewa, Khalti, connectIPS and Fonepay are certified, and at least one Cybersource bank.
- [x] Drivers that are not certified cannot run live by accident. *Checked for every configured provider.*
- [ ] A payment completed after the browser closes is reconciled without manual work. *Tested for eSewa, Khalti, connectIPS, MyPay and Fonepay QR. Not possible for a Fonepay redirect, which cannot be looked up without the customer's return, or for a Cybersource bank with neither REST keys nor a webhook. Those end as `PaymentUnresolved`.*
- [x] A forged, repeated or altered callback cannot complete, cancel or fail a payment. *Checked for every configured provider.*
- [x] No secret appears in logs, exceptions or stored payloads during the full test run. *Checked after every test.*
- [ ] Tests pass on every supported Laravel, PHP and database version.
- [ ] A new user can complete an eSewa sandbox payment in 10 minutes using only the README.

---

## 8. Open decisions

| # | Decision | Recommendation | Affects |
|---|---|---|---|
| D1 | What to do with a reused reference | Reject it; the application creates a new reference per attempt | 1.1.1, 1.1.3 |
| D2 | How providers are identified | String key, with the enum kept for built-in providers | 4.1.1 |
| D3 | Minimum Laravel version | **Decided 2026-12-22:** Laravel 12 and later | 5.1.1, 5.1.2 |
| D4 | Unconfirmed drivers in 1.0 | Ship them marked experimental, with live mode blocked | 3.3.1 |
| D5 | NPI driver | **Done:** removed | 3.3.11 |
| D6 | Payments when storage is disabled | Keep as a low-level mode without rechecks, refunds or safety guarantees | Phases 1 and 2 |
| D7 | Personal data retention period | Let the application choose; take legal advice for the documented default | 2.5.1 |
