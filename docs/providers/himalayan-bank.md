# Himalayan Bank

Driver key: `hbl` · Class: `Anil\EPay\Drivers\Card\HimalayanBankDriver`

Cards on 2C2P's PACO hosted payment page. The bank lists Visa, Mastercard, American Express and UnionPay.

> ⚠ **Unconfirmed.** The driver follows 2C2P's published documentation, but nobody has tried it with a Himalayan Bank account. Live mode stays blocked until you set `allow_live`. The `/api/1.0` paths and the `CompanyApiKey` header come from two public plugins for this bank; 2C2P's pages describe `/api/2.0`. Ask the bank which one your account uses, and change it with `endpoint_override` if needed.

## Settings

| Env | What it is |
|---|---|
| `HBL_OFFICE_ID` | Office ID from the bank |
| `HBL_API_KEY` | API key, also called access token |
| `HBL_ENCRYPTION_KEY_ID` | ID of the bank's encryption key |
| `HBL_MERCHANT_SIGNING_KEY` | Your private key for signing |
| `HBL_MERCHANT_DECRYPTION_KEY` | Your private key for reading answers |
| `HBL_PACO_ENCRYPTION_KEY` | The bank's public encryption key |
| `HBL_PACO_SIGNING_KEY` | The bank's public signing key |
| `HBL_REFUND_USERNAME` | Optional. Your user in the bank's portal; turns on refunds |
| `HBL_REQUEST_3DS` | Optional, default `true`. Ask for 3-D Secure |

A key can be PEM, or a single line of base64 without the `BEGIN` and `END` lines. Keep the two private keys out of Git.

## How it works

1. `EPay::checkout()` asks the bank for a payment page and sends the customer there. Every message is signed (PS256) and then encrypted (RSA-OAEP with A128CBC-HS256).
2. The customer returns to the package. The return is not signed, so it only says which payment to ask about.
3. The bank also sends a signed notification to `/epay/webhook/hbl`. The package checks who signed it, and then asks the bank for the result.
4. The payment completes only when the bank's transaction list shows this order, this office, and the same amount and currency.

A payment whose customer closed the browser is completed by the notification or by `epay:recheck`.

## Statuses

| Bank | Package |
|---|---|
| `A` authorised, `S` settled | `completed` |
| `P` pending | `pending` |
| `F` failed | `failed` |
| `V` voided | `cancelled`, or `refunded` if it was already paid |
| Anything else | `ambiguous`, checked again later |

2C2P gives these letters as examples, not as a complete list. The bank settles an authorised payment itself, so `A` counts as paid. Confirm this with the bank.

## Voids and refunds

`EPay::void()` works before the bank settles the payment. `EPay::refund()` works after that, and needs `HBL_REFUND_USERNAME`.

If the bank answers that a refund still needs approval in its portal, the refund is stored as `unknown`. Approve or reject it there, then call [`EPay::resolveRefund()`](../guides/refunds.md).

## Other currencies

The bank offers NPR and USD. To accept both, set `currencies` as described for [Cybersource cards](cybersource-banks.md#currencies-other-than-npr).

## Sources

Read in December 2026:

- <https://devzone.2c2p.com/docs/integration-1> (encryption)
- <https://devzone.2c2p.com/reference/payviapaymentpage>, <https://devzone.2c2p.com/reference/getpaymenttransactionlist>
- <https://devzone.2c2p.com/reference/cancel>, <https://devzone.2c2p.com/reference/refund>
- <https://devzone.2c2p.com/docs/payment-result-notification-1>
- <https://github.com/rv8820/wp-travel-engine-hbl-payment-gateway> and <https://github.com/Kreetancraft/laravel-payment-gateway> (community)
