# Upgrade guide

## 0.x → 1.0

The package was rewritten around a single `PaymentGateway` contract.

| Before | After |
|---|---|
| `Khalti::initiateTransaction($amount, $orderId, $name, $customer)` | `EPay::driver('khalti')->initiate(new PaymentRequest(Money::rupees($amount), $orderId, $name, Customer::fromArray($customer)))` |
| `Khalti::verifyTransaction($pidx)` | `EPay::driver('khalti')->verify($orderId, $expected, ['provider_reference' => $pidx])` or simply `EPay::confirm($orderId)` |
| `Esewa` facade | `EPay::driver('esewa')` |
| `config('khalti.*')` | `config('epay.drivers.khalti.*')` |

Amounts are now `Money` objects stored in paisa. `Money::rupees(100)` is 10 000 paisa; Khalti receives paisa, eSewa receives rupees, the drivers convert.

### Providers that changed

- **Prabhu Pay and PayWell** are gone. Delete their blocks from your published `config/epay.php`. Stored payments keep their data.
- **Himalayan Bank and Nabil Bank** no longer use Cybersource. Replace the `hbl` and `nabil` blocks with the ones in the package's `config/epay.php`, and set the new values in `.env`. See [Himalayan Bank](providers/himalayan-bank.md) and [Nabil Bank](providers/nabil-bank.md). If your bank really gave you Secure Acceptance keys, keep your old block: it still works with `'driver' => 'cybersource'`.
- **Hamro Pay** needs new settings. See [Hamro Pay](providers/hamropay.md).
