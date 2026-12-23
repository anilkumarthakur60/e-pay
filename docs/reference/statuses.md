# Statuses

`$transaction->status` is an `Anil\EPay\Enums\PaymentStatus`. Use `label()` to show it to a customer in English or Nepali.

| Status | Meaning |
|---|---|
| `initiated` | Started; the customer was sent to the provider |
| `pending` | The provider has no final answer yet |
| `ambiguous` | The answer was unclear, so it is not treated as paid or failed |
| `not_found` | The provider does not know the payment yet |
| `completed` | Paid and confirmed with the provider |
| `failed` | Declined |
| `cancelled` | Cancelled by the customer |
| `expired` | Not paid in time |
| `partially_refunded` | Part of the money was returned |
| `refunded` | All of the money was returned |

A payment only moves forward: an old callback cannot turn a completed payment back into a pending or failed one.

Deliver only when a payment is `completed`. To list the ones that need a person:

```php
use Anil\EPay\Models\Transaction;

Transaction::needsReview()->get();
```
