# Test credentials

Sandbox and test credentials **published by the providers themselves**, collected during the October 2026 documentation audit.

These are shared, public test accounts. They only work against sandbox endpoints (`EPAY_MODE=sandbox`). Never put them in a live config, and never put your own merchant credentials in this file.

Providers marked "issued on request" publish no public test account. You get one from their merchant team during onboarding.

## Summary

| Provider | Public test credentials | Source |
|---|---|---|
| eSewa | Yes: merchant keys and customer logins | Official developer portal |
| Khalti | Customer logins public; merchant key from free test signup | Official developer portal |
| Fonepay | Yes, but community-published merchant kits | Fonepay sample code and public tutorials |
| MyPay | Sandbox API key only | Official merchant docs |
| Cybersource cards | Test card numbers | Official developer portal |
| IME Pay | Issued on request | — |
| connectIPS, NepalPay QR | Issued on request by NCHL | — |
| NPS, SCT | Issued on request | — |
| CellPay, Namaste Pay, CG Pay, QPay, MOCO, Hamro Pay, iPay | Issued on request | — |

---

## eSewa (ePay v2)

Source: <https://developer.esewa.com.np/pages/Epay>, <https://developer.esewa.com.np/pages/Test-credentials>

### Merchant keys

These are the package defaults, so eSewa works with no `.env` entries.

```dotenv
ESEWA_MODE=sandbox
ESEWA_PRODUCT_CODE=EPAYTEST
ESEWA_SECRET_KEY="8gBm/:&EnhH.1/q"
```

### Customer login on the eSewa test checkout

Two official pages list slightly different accounts. Try the first set, then the second.

| Source page | eSewa ID | Password | MPIN | OTP / token |
|---|---|---|---|---|
| Test-credentials | `9711111111`, `9711111112`, `9711111113` | `Test@123` | `1122` | `123456` |
| Epay | `9711111111` to `9711111114` | `Nepal@123` | `1122` | `123456` |
| Epay-V2 (older page) | `9806800001` to `9806800005` | `Nepal@123` | `1122` | `123456` |

---

## Khalti (KPG-2)

Source: <https://docs.khalti.com/khalti-epayment/>, <https://docs.khalti.com/getting-started/>

### Merchant key

There is no shared merchant key. Create a free test merchant:

1. Sign up at <https://test-admin.khalti.com/#/join/merchant>. Use OTP `987654` when asked.
2. Copy the secret key from the test dashboard. It is labelled "live" even on the test dashboard.

```dotenv
KHALTI_MODE=sandbox
KHALTI_SECRET_KEY=<key from test-admin.khalti.com>
```

### Customer login on the Khalti test checkout

| Khalti ID | MPIN | OTP |
|---|---|---|
| `9800000000`, `9800000001`, `9800000002`, `9800000003`, `9800000004`, `9800000005` | `1111` | `987654` |

### Sandbox limits

- Maximum NPR 200 per transaction.
- Minimum NPR 10 (1000 paisa).
- Only wallet payments work. E-banking and cards are disabled in the sandbox.

---

## Fonepay

Source: Fonepay's Java sample and several independent public integration kits. Fonepay has no public developer portal, so treat these as community-published.

### Redirect gateway (shared dev merchant)

```dotenv
FONEPAY_MODE=sandbox
FONEPAY_PID=NBQM
FONEPAY_SECRET_KEY=a7e3512f5032480a83137793cb2021dc
```

### Dynamic QR (from the Fonepay Dynamic QR API document v1.1)

| Field | Value |
|---|---|
| Merchant code | `fonepay123` |
| Secret | `fonepay` |
| Username | `bijayk` |
| Password | `password` |
| Host | `uat-new-merchant-api.fonepay.com` |

The driver reads the merchant code and secret from `FONEPAY_PID` and `FONEPAY_SECRET_KEY`, so QR testing needs its own values there:

```dotenv
FONEPAY_PID=fonepay123
FONEPAY_SECRET_KEY=fonepay
FONEPAY_QR_USERNAME=bijayk
FONEPAY_QR_PASSWORD=password
```

### Customer login on the dev bank page

The dev checkout currently routes to Global IME Bank's dev login.

| Field | Value |
|---|---|
| Mobile number | Any 10-digit number starting with `98` |
| Password | Any |
| OTP | Any |

---

## MyPay

Source: <https://docs.mypay.com.np/merchants>

The official docs publish only the sandbox API key. The merchant id, username and password come from the MyPay merchant portal after registration.

```dotenv
MYPAY_MODE=sandbox
MYPAY_SECRET_KEY="urhYBpW+9sl8NjBb/ek3fzy0OqdXAQAlQw4TWUo92v8="
MYPAY_MERCHANT_ID=<from merchant portal>
MYPAY_USERNAME=<from merchant portal>
MYPAY_PASSWORD=<from merchant portal>
```

The reference (OrderId) must be at least 6 characters.

---

## Cybersource bank card gateways

Source: <https://developer.cybersource.com/hello-world/testing-guide.html>

### Merchant keys

There are no shared keys. Your acquiring bank (NIC Asia, Global IME, Laxmi Sunrise) gives you a login to the test Business Center at <https://businesscentertest.cybersource.com>. Create a Secure Acceptance profile there to get the `access_key`, `profile_id` and `secret_key`.

### Test cards

| Card | Number |
|---|---|
| Visa | `4111 1111 1111 1111` |
| Mastercard | `5555 5555 5555 4444` |
| Mastercard (2-series) | `2222 4200 0000 1113` |
| American Express | `3782 8224 6310 005` |
| Discover | `6011 1111 1111 1117` |

| Field | Value |
|---|---|
| Expiry | Any date in the future |
| CVV | Any 3 digits (4 for Amex) |

These cards only work on `testsecureacceptance.cybersource.com`. Your bank's test plan lists the amounts or cards that force a decline for its processor.

---

## Nepal Payment Solution (NPS)

No public test credentials. NPS emails the merchant id, merchant name, API username and password, and secret key after you apply for UAT access.

On the sandbox checkout, choose any wallet and enter the OTP shown on the screen. For cards, NPS forwards to the acquiring bank's test host, so the Cybersource Visa test card `4111 1111 1111 1111` usually works.

---

## Issued on request

These providers publish no test accounts. Contact them for a staging merchant and test wallet.

| Provider | How to get test credentials |
|---|---|
| IME Pay | IME Pay merchant team. Staging runs on port 7979 and needs your server IP allowlisted. |
| connectIPS | Enrol through your settlement bank. NCHL emails the merchant id, app id, app password and the UAT `CREDITOR.pfx`. |
| NepalPay QR | NCHL merchant kit through your acquiring bank: `NPI.pfx`, user id, API credentials and hosts |
| SCT | SCT or your acquiring bank. Phone +977-1-4546414, email info@sct.com.np |
| Himalayan Bank | The bank's card team: office ID, API key and public keys for 2C2P's test system |
| Nabil Bank | The bank's card team: merchant ID and password |
| CG Pay | <https://cgpay.com.np/Home/SignUp>, support@cgpay.com.np |
| QPay | <https://qpay.com.np/contact>, +977-9861493364 |
| CellPay | Cellcom support |
| Namaste Pay, MOCO, iPay | No public contact found for merchant API access |
