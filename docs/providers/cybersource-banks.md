# Cybersource bank card gateways

Driver: `cybersource` (`Anil\EPay\Drivers\Card\CybersourceDriver`) — Secure Acceptance Hosted Checkout.
Spec: `requirement.md` §6.9. Verified against the official Cybersource documentation in Oct 2026;
every "Source" link below is the page the value was taken from.

One driver class serves every Nepali bank that fronts Cybersource. Each bank is its own
config instance; the only differences are credentials and the `acquirer` label.

## Which banks actually use Cybersource Secure Acceptance

| Instance | Acquirer | Env prefix | What the bank publishes (Oct 2026) |
|---|---|---|---|
| `nicasia` | NIC Asia Bank | `NICASIA_*` | **Cybersource confirmed.** Product page <https://www.nicasiabank.com/nic-asia-payment-gateway-cybersource/>, blog <https://blog.nicasiabank.com/cybersource-payment-gateway/> ("hosted and self-hosted Rest and SOAP API Integrated gateway"), helpdesk <https://helpdesk.nicasiabank.com/support/solutions/articles/35000164571-cybersource-internet-payment-gateway-ipg-> (needs a NIC Asia current account + service agreement; tech support `cybs_support@nicasiabank.com`), apply at <https://iserve.nicasiabank.com/merchant-acquisition/card-payment-gateway>. |
| `gibl` | Global IME Bank | `GIBL_*` | **Cybersource confirmed** by the bank: "powered by CyberSource", API/SDK + WooCommerce plugin + self-hosted checkout — <https://www.globalimebank.com/products/payment-solutions/global-payment-gateway/> (Apply Now form <https://forms.cloud.microsoft/r/4J8Y8Wr7hr>, `globalconnect@gibl.com.np`). The May-2025 launch press names NCHL as partner; the bank page is authoritative. |
| `laxmi` | Laxmi Sunrise Bank | `LAXMI_*` | **Cybersource (via NePS)** per the Jan-2024 launch (sharesansar.com, "collaboration between Laxmi Sunrise Bank, NePS, and Cybersource"). Bank page <https://www.laxmisunrise.com/laxmi-sunrise-e-commerce-payment-gateway/>: apply at a branch, NPR 10,000 joining fee, NPR 5,000/year from year 2, `cx@laxmisunrise.com`. |
| `nimb` | Nepal Investment Mega Bank | `NIMB_*` | **Unverified.** Only third-party integrators claim "NIMB Cybersource Payment Gateway"; the bank publishes nothing. Confirm with NIMB before relying on this instance. |
| `sbl` | Siddhartha Bank | `SBL_*` | ⚠ **Not Cybersource.** "Siddhartha Online Payment Gateway" launched May 2025 with NCHL (Visa/MC). No Cybersource material found. |
| `ebl` | Everest Bank | `EBL_*` | ⚠ **No e-commerce gateway found.** Everest moved card issuing/acquiring to NCHL's EFT switch (July 2026); nothing about a Cybersource merchant gateway. |

Instances marked ⚠ stay in `config/epay.php` for completeness; if the bank's kit is not
Secure Acceptance (`access_key` / `profile_id` / `secret_key`, hosted `/pay` form) this driver
will not work for it. NMB Bank (not configured) also launched an NCHL-based card gateway in
Dec 2025.

```php
EPay::driver('nicasia')->initiate($request);   // returns a POST PaymentRedirect
EPay::driver('gibl')->handleCallback($request->all());
```

Himalayan Bank and Nabil Bank run their own gateways: see [Himalayan Bank](himalayan-bank.md) and [Nabil Bank](nabil-bank.md).

## Other banks

Checked in December 2026 through public pages and news. "Nothing found" does not mean that the bank has no gateway, so ask your bank.

| Bank | Card checkout for merchants |
|---|---|
| Siddhartha, NMB | Gateway with NCHL. NCHL publishes no documentation, so there is no driver |
| Machhapuchchhre | GetPay, by Citytech with NCHL. No public documentation |
| Nepal SBI | A 2016 gateway for India–Nepal payments, not a card checkout |
| Kumari, Prabhu, Sanima, Citizens, Prime, Nepal Bank, Rastriya Banijya, Agricultural Development, Standard Chartered | Nothing found |

In September 2026, NCHL's gateway was reported to have six member institutions and more than 115 merchants.

## Currencies other than NPR

Every driver takes only NPR until you list more. If your bank has enabled USD on your account, add it to the bank's block in `config/epay.php`:

```php
'nicasia' => [
    // ...
    'currencies' => ['NPR', 'USD'],
],
```

```php
EPay::checkout(new PaymentRequest(Money::rupees('25.00', 'USD'), 'ORDER-1'), 'nicasia');
```

`Money::rupees()` takes the main unit of any currency, so this is 25 dollars. The currency must match when the payment is checked: Rs 25 never settles a USD 25 payment. Refunds must use the currency of the payment. Only currencies with two decimals work, and a driver's `min_amount_paisa` and `max_amount_paisa` apply to every currency in its smallest unit.

## Credentials

| Config key | Env | Required | Where it comes from |
|---|---|---|---|
| `access_key` | `{BANK}_ACCESS_KEY` | yes | Business Center → Payment Configuration → Secure Acceptance Settings → profile → Security → "+" (signature version 1, HMAC-SHA256). The panel closes after 30 s; copy both keys. |
| `profile_id` | `{BANK}_PROFILE_ID` | yes | Same screen; the hosted-checkout profile the bank created for you |
| `secret_key` | `{BANK}_SECRET_KEY` | yes | Shown once with the access key. **Keys expire after two years**; test and production need separate keys. |
| `mode` | `{BANK}_MODE` | no | `sandbox` (default) or `live` |
| `locale` | — | no | defaults to `en-us` (the only value the field reference documents) |
| `webhook_url` | — | no | Merchant POST URL; defaults to the package route `/epay/webhook/{instance}`, `false` omits the field |
| `merchant_id` | — | for REST | Cybersource merchant ID (the Business Center org) |
| `rest_key_id` | — | for REST | Business Center → Key Management → REST shared secret: the key id |
| `rest_shared_secret` | — | for REST | The base64 shared secret paired with that key id |
| `rest_auth` | — | no | `jwt` (default) or `http_signature` (**deprecating March 2027**) |
| `endpoint_override` | — | no | `['pay' => ..., 'api' => ...]` for QA environments |

Source: <https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-payment-configuration/sa-security-keys.html>

`access_key`, `profile_id` and `secret_key` are enough for initiate, the signed callback and
the Merchant POST notification. Add the three REST keys for `verify()` without a callback
(Transaction Search) and for `refund()`.

## Onboarding

1. Sign a merchant acquiring agreement with the bank. The bank owns the Cybersource merchant
   account; you get a login to the **test** Business Center
   (<https://businesscentertest.cybersource.com>) first, the live one
   (<https://businesscenter.cybersource.com>) after certification.
2. In the Business Center create (or ask the bank to create) a Secure Acceptance **Hosted
   Checkout** profile. Enable the card types the bank acquires (Visa, Mastercard, sometimes
   UnionPay), the currencies you need, and — if you do not send every `bill_to_*` field — tick the
   billing fields on the profile's checkout configuration so the hosted page collects them.
3. Under the profile's *Customer Response* settings set the return URLs and the *Merchant POST
   URL*. The package sends `override_custom_receipt_page`, `override_custom_cancel_page` and
   `override_backoffice_post_url` with every form (all must be HTTPS/TLS 1.2+); Cybersource only
   honours overrides when the corresponding profile setting is enabled.
4. Generate a security key for the profile: that is your `access_key` + `secret_key`.
5. Run the bank's certification script (ACCEPT, DECLINE, CANCEL, 3DS flow) against the test
   profile, then they promote the profile to live and you repeat step 4 for live keys.

## Test cards (sandbox)

Source: <https://developer.cybersource.com/hello-world/testing-guide.html> — "work only in the
sandbox. If no expiration date is provided, use any expiration date after today's date. If
the card verification code is required and is not provided, use any 3-digit" value.

| Card | Number |
|---|---|
| Visa | `4111 1111 1111 1111` |
| Mastercard | `5555 5555 5555 4444`, `2222 4200 0000 1113` |
| American Express | `3782 8224 6310 005` |
| Discover | `6011 1111 1111 1117` |
| China UnionPay | patterns on the SA testing page, e.g. `62XXX199998XXX19` with X → 0 |

The bank's test plan tells you which amounts/cards return DECLINE for its processor.
Decision Manager REVIEW can be forced by configuring a test rule in the Business Center.

## Flow

1. `initiate()` builds a hidden-field form POSTed to `https://testsecureacceptance.cybersource.com/pay`
   (live: `https://secureacceptance.cybersource.com/pay`; India: `secureacceptance.in.cybersource.com`).
   Source: <https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-payment-txns/sa-endpoints-txn-types.html>.
   Fields: `access_key`, `profile_id`, `transaction_uuid` (ASCII ≤ 50), `signed_field_names`,
   `unsigned_field_names`, `signed_date_time` (`yyyy-MM-DDThh:mm:ssZ`, UTC), `locale`,
   `transaction_type=sale`, `reference_number` (≤ 50; ≤ 40 on the Asia/Middle East/Africa
   gateway), `amount` (digits with `.`), `currency`, `bill_to_*` from the `Customer`, the
   three override URLs, and `signature`. Every field is signed ("All request fields should be
   signed to prevent data tampering" — only `card_number`, `card_cvn`, `signature` are not, and
   the hosted page collects those). `transaction_uuid` defaults to `{reference}-{8 hex}` and is
   returned in `PaymentRedirect::$meta['transaction_uuid']`; pin it via `meta['transaction_uuid']`.
   Extra Secure Acceptance fields can be passed through `meta['cybersource' => [...]]`.
   Source: <https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-wm-api-fields.html>.
2. **Signature** = `base64(HMAC-SHA256("k1=v1,k2=v2,…" in signed_field_names order, secret_key))`
   — exactly `security.php` from the official PHP sample (php.zip on
   <https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-samples-scripting-languages.html>).
3. Cybersource POSTs the result back to the receipt page. `handleCallback()` re-signs the reply's
   `signed_field_names` with the shared secret and throws `InvalidSignatureException` on
   mismatch. Because the shared secret is known only to you and Cybersource, a valid callback
   **is** trustworthy, so the result is returned with `verified: true`.
4. **Merchant POST URL (webhook).** The same signed payload is POSTed server-to-server to
   `override_backoffice_post_url` for ACCEPT, REVIEW, DECLINE, ERROR and CANCEL (plus
   `card_type_name`, which the browser POST never carries). The driver implements
   `SupportsWebhook`; the package route `/epay/webhook/{instance}` verifies and records it.
   Source: <https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-notification-types.html>.
5. `verify($reference, $expected, ['callback' => $payload])` (or `['webhook' => ...]`) returns the
   same signed result after asserting the amount. Without a callback it calls the REST
   Transaction Search when `merchant_id` + `rest_key_id` + `rest_shared_secret` are set,
   otherwise throws `GatewayException`.

## Status mapping

| `decision` | Status | Reason codes Cybersource sends with it |
|---|---|---|
| `ACCEPT` | COMPLETED | 100, 110 |
| `REVIEW` | PENDING ("Authorization was declined; however, a capture might still be possible" — settle or reject in the Business Center, then re-verify) | 200, 201, 230, 520 |
| `DECLINE` | FAILED | 102, 200, 202–205, 207, 208, 210, 211, 221, 222, 230–234, 236, 240, 475, 476, 478, 481 |
| `ERROR` | FAILED | 102, 104, 150, 151, 152 |
| `CANCEL` | CANCELLED | — |

Source: notification-types page above and
<https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-reason-codes.html>.

`PaymentResult::$meta` carries `acquirer`, `decision`, `reason_code`, `card_type` (`001` Visa,
`002` Mastercard, `003` Amex, `007` JCB, `062` UnionPay, …), `card_type_name`, `card_number`
(masked), `auth_code`, `source` (`callback` | `webhook` | `rest`); `raw['acquirer']` is also set.

## REST API (Transaction Search, refunds, voids)

Hosts: sandbox `apitest.cybersource.com`, live `api.cybersource.com` (India `api.in.cybersource.com`).

- **Transaction Search** `POST /tss/v2/searches` with
  `{save:false, name, timezone:"UTC", query:"clientReferenceInformation.code:{reference}", offset:0, limit:20, sort:"submitTimeUtc:desc"}`.
  Source: <https://developer.cybersource.com/docs/cybs/en-us/txn-search/developer/all/rest/txn-search/txn-search-intro/txn-search-request.html>,
  query syntax <https://developer.cybersource.com/docs/cybs/en-us/txn-search/developer/all/rest/txn-search/txn-search-intro/txn-filtering.html>,
  response model `TssV2TransactionsPost201Response` in the official SDK
  (<https://github.com/CyberSource/cybersource-rest-client-php/tree/master/lib/Model>):
  `_embedded.transactionSummaries[]{id, submitTimeUtc, merchantId, status, applicationInformation{reasonCode, rCode, rFlag, applications[]{name, status, reasonCode, rCode, rFlag, rMessage, reconciliationId}}, clientReferenceInformation.code, orderInformation.amountDetails{totalAmount, currency}, paymentInformation.card{suffix, prefix, type}, processorInformation.approvalCode}`.
  `rCode`: `1` success, `0` declined, `-1` error. A SA `sale` shows `ics_auth` + `ics_bill`;
  a later `ics_void` / `ics_auth_reversal` → CANCELLED, `ics_credit` → REFUNDED (a void newer than
  a credit cancelled that credit, so both are ignored)
  (application names: <https://developer.cybersource.com/docs/cybs/en-us/txn-search/developer/all/rest/txn-search/txn-applications.html>).
  Mapping: reason `100` / `rCode 1` / `SOK` → COMPLETED; `475`/`480`, `DREVIEW`/`DAUTHENTICATE` → PENDING;
  empty → AMBIGUOUS; anything else → FAILED. No summaries → NOT_FOUND.
- **Refund** `POST /pts/v2/payments/{transaction_id}/refunds` with
  `{clientReferenceInformation:{code}, orderInformation:{amountDetails:{totalAmount, currency}}}`
  (`SupportsRefund`; `Capability::Refund` is advertised only when REST keys are present).
  `{id}` is the `transaction_id` from the signed reply (`PaymentResult::$providerReference`); the
  driver looks it up through Transaction Search when `RefundRequest::$providerReference` or
  `$amount` is null. Response `status`: `PENDING` (accepted, settles in the next batch) →
  `RefundResult::$success = true`; `DECLINED` / `INVALID_REQUEST` → false.
  Source: SDK `lib/Api/RefundApi.php` and `lib/Model/PtsV2PaymentsRefundPost201Response.php`.
  Cybersource states this endpoint is for payments where authorization and capture were
  requested together — which is what a Secure Acceptance `sale` is.
- **Void** `POST /pts/v2/payments/{transaction_id}/voids` with `{clientReferenceInformation:{code}}`
  (`SupportsVoid`, used by `EPay::void()`). Cancels the sale before it is sent to the processor; ask your bank
  for its cut-off time. `VOIDED` / `CANCELLED` → success, `FAILED` → failed, anything else → unknown.
  Source: SDK `docs/Model/VoidPaymentRequest.md` and `PtsV2PaymentsVoidsPost201Response.md`.
- **Authorization reversal** `POST /pts/v2/payments/{transaction_id}/reversals` with
  `{clientReferenceInformation:{code}, reversalInformation:{amountDetails:{totalAmount, currency}}}`, through
  `EPay::driver('nicasia')->reverseAuthorization($reference)`. Checkout uses `sale`, which captures at once, so
  you need this only for authorizations created outside this package. Nothing is stored. `REVERSED` → CANCELLED,
  anything else → AMBIGUOUS. Source: SDK `docs/Model/AuthReversalRequest.md` and `PtsV2PaymentsReversalsPost201Response.md`.
- **Lookup** `EPay::driver('nicasia')->lookupTransaction($reference)` returns the Transaction Search result.
- Void and reversal follow the published format but have not been tried against a bank's test account.
- **Authentication**
  - `rest_auth=http_signature`: `Signature: keyid="…", algorithm="HmacSHA256", headers="host date request-target digest v-c-merchant-id", signature="…"`,
    signing string `host: …\ndate: …\nrequest-target: post /tss/v2/searches\ndigest: SHA-256=…\nv-c-merchant-id: …`
    (`digest` omitted for GET), `Date` RFC 1123 GMT, HMAC key = base64-decoded shared secret.
    Cybersource marks this **"Deprecating March 2027"**.
    Source: <https://developer.cybersource.com/docs/cybs/en-us/platform/developer/all/rest/rest-getting-started/restgs-http-message-intro/restgs-http-message-conf-intro.html>.
  - `rest_auth=jwt`: `Authorization: Bearer <JWS>` with header `{alg:HS256, typ:JWT, kid}` and
    claims `{digest, digestAlgorithm:"SHA-256", iat, exp (≤ iat+120 s), iss, jti (UUID v4), request-host, request-method, request-resource-path, v-c-jwt-version:"2", v-c-merchant-id}`
    signed HS256 with the base64-decoded shared secret. Same key pair as HTTP signature.
    Source: <https://developer.cybersource.com/docs/cybs/en-us/platform/developer/all/rest/rest-getting-started/restgs-jwt-shared-secret-intro/restgs-jwt-con-shared-secret-intro.html>.

## Quirks

- **Reason codes 475 / 476 / 478**: `475` = cardholder enrolled for payer authentication (the
  hosted page runs the 3-D Secure challenge; you only see this on silent-order-post or in REST
  summaries while the challenge is open); `476` = payer authentication could not be completed;
  `478` = strong customer authentication required. All come with `decision=DECLINE`.
- **Duplicate `transaction_uuid`** (reason 104): the same `access_key` + `transaction_uuid`
  within 15 minutes is rejected; the driver randomises the suffix per `initiate()` call for
  exactly this reason.
- **`signed_date_time`**: "Your system time must be accurate to avoid payment processing errors".
  Keep the server on NTP and do not cache the redirect form.
- **`bill_to_*`** forename, surname, email, address_line1, city and country are *required for a
  sale*; `bill_to_phone` is optional for cards. Send them from the `Customer` DTO or let the
  hosted page collect them (profile billing-field configuration).
- Cybersource sends the callback as `application/x-www-form-urlencoded` with a `utf8=✓` field;
  pass `$request->all()` straight through, do not re-encode.
- `auth_time` is documented only as "Time of authorization in UTC" (String 20); live replies use
  `2026-01-01T120005Z`, which the driver parses alongside ISO-8601.
- `/silent/pay` belongs to the Secure Acceptance **Checkout API** (silent order post); it is in
  the endpoint map for completeness but this driver only uses the hosted `/pay`.
