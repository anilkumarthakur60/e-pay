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
