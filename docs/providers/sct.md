# SmartChoice Technologies (SCT)

Driver: `sct` (`Anil\EPay\Drivers\Card\SctDriver`) — hosted payment page for SCT-network cards.
Spec: `requirement.md` §6.10.

> ⚠ SCT does not publish its e-commerce merchant API. Checked Oct 2026: the developer portal
> <https://docs.sct.com.np/> documents only **SMART PAY** (inter-bank fund transfer),
> **SMART QR** and **SMART SWITCH**; <https://sct.com.np/products/card-services/> lists
> "eCommerce" acquiring with no integration material; and `sandbox.sct.com.np` /
> `epay.sct.com.np` do not resolve in DNS. Endpoints, field names and the checksum recipe in
> this driver follow the spec's outline and **must be confirmed against the merchant kit SCT
> sends after onboarding**. Everything that may need adjusting is marked `⚠` in
> `src/Drivers/Card/SctDriver.php`, and every URL can be replaced through
> `endpoint_override` without touching code.

## Credentials

| Config key | Env | Required |
|---|---|---|
| `merchant_id` | `SCT_MERCHANT_ID` | yes |
| `secret_key` | `SCT_SECRET_KEY` | yes (HMAC key from the merchant kit) |
| `return_url` | `SCT_RETURN_URL` | no — defaults to `epay.urls.success` / package callback |
| `mode` | `SCT_MODE` | no — `sandbox` or `live` |
| `endpoint_override` | — | no — `['pay' => ..., 'status' => ...]` |

## Onboarding

1. Contact SCT or your acquiring bank; SCT-network card acceptance is usually arranged
   through the bank that issues your merchant account.
   SCT: Panipokhari, Kathmandu-3 (P.O. Box 13162), +977-1-4546414 / 4543136 / 4514155,
   toll-free 16600144155, info@sct.com.np (site mailto: frontdesk@sct.com.np).
   The public API portal is <https://docs.sct.com.np/> (SMART PAY / QR / SWITCH only).
2. You receive a merchant kit: merchant id, HMAC secret, UAT URLs, and a test card set.
3. Set `SCT_MODE=sandbox` and the UAT URLs via `endpoint_override` until SCT confirms the
   production host; then switch `SCT_MODE=live`.

## Flow

1. `initiate()` POSTs `merchant_id`, `order_id`, `amount` (**paisa**), `currency`, `description`,
   `return_url`, `cancel_url` and `checksum` to the hosted page.
   `checksum = hex(HMAC-SHA256("merchant_id|order_id|amount|return_url"))`.
2. SCT returns the customer to `return_url` with `order_id`, `txn_id`, `status`, `amount`,
   `checksum`. `handleCallback()` recomputes
   `hex(HMAC-SHA256("merchant_id|order_id|txn_id|status|amount"))` and throws
   `InvalidSignatureException` on mismatch. The result is **not** verified.
3. `verify()` POSTs `{merchant_id, order_id, checksum}` (checksum over `merchant_id|order_id`)
   to the status API and maps the reply. If the reply carries a `checksum` it is validated
   with the callback recipe. Amount is asserted on COMPLETED.

## Status mapping

| SCT `status` | Status |
|---|---|
| `SUCCESS` | COMPLETED |
| `FAILED` | FAILED |
| `PENDING` | PENDING |
| `CANCELLED` | CANCELLED |
| `NOT_FOUND` | NOT_FOUND |
| other | AMBIGUOUS |

## Quirks

- Amount is sent in paisa (integer) and parsed back as paisa. If the merchant kit says rupees,
  change the two `Money::paisa` / `->paisa` spots in the driver.
- The checksum field order lives in `SctDriver::CHECKSUM_FIELDS`; adjust it there if the kit
  differs. The tests spell out the expected recipe independently (`sctChecksum()` in
  `tests/Unit/Drivers/Card/SctDriverTest.php`), so update both together.
