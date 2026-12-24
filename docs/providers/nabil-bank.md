# Nabil Bank

Driver key: `nabil` · Class: `Anil\EPay\Drivers\Card\NabilBankDriver`

Cards (Visa, Mastercard and UnionPay) on Nabil's own ePayment page.

> ⚠ **Unconfirmed.** Nabil publishes no documentation. This driver follows a third-party WordPress plugin, nepal-payments-hub-nabil 1.0.0, and the bank's hosts did not answer when checked in December 2026. Compare every field with the bank's kit before you set `allow_live`.

## Settings

| Env | What it is |
|---|---|
| `NABIL_MERCHANT_ID` | Merchant ID |
| `NABIL_PASSWORD` | Password, sent in every request |
| `NABIL_RETURN_URL` | Optional return address |

## How it works

| Step | Request |
|---|---|
| Start | `POST /api/EPayment/Initiate`; the answer has `data.redirectionUrl` |
| Return | `?status=&message=&transactionId=&invoiceNo=`, not signed |
| Check | `POST /api/EPayment/CheckStatus` with `invoiceNo` and `transactionId`; status `00` means paid |

Hosts: `stagesys.nabilbank.com` for testing and `sys.nabilbank.com` for live.

## Limits to know about

- **No amount.** The bank does not report how much was paid, so completed payments have `meta['amount_unverified']`. See the [QR guide](../guides/qr.md#providers-that-do-not-report-an-amount).
- **Closed browsers.** The bank can only be asked with the `transactionId` from the customer's return. If the customer pays and closes the browser, the payment stays open and ends in the review list. Look it up in the bank's portal.
- **Failures.** Only `00` is documented. Any other status keeps the payment open instead of failing it.
- **Refunds.** None through the API. Refund at the bank and record it with `EPay::recordManualRefund()`.
