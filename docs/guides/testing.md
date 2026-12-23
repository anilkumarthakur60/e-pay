# Testing

## In your test suite

`EPay::fake()` replaces every provider, so nothing leaves your computer:

```php
use Anil\EPay\Drivers\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Facades\EPay;

EPay::fake();

$this->post('/checkout');
EPay::assertInitiated('ORDER-1', fn ($request) => $request->amount->paisa === 10000);

FakeDriver::settle('ORDER-1', PaymentStatus::Completed);
EPay::confirm('ORDER-1');   // fires PaymentSucceeded
```

| Helper | What it does |
|---|---|
| `EPay::assertNothingInitiated()` | No payment was started |
| `EPay::settleLate('ORDER-1')` | The customer paid after leaving; the recheck finds it |
| `EPay::sendWebhook('ORDER-1')->assertOk()` | The provider's webhook arrives |
| `EPay::assertWebhookHandled('ORDER-1')` | The webhook was processed |
| `EPay::failNextRefund('Balance too low')` | The next refund is declined |
| `EPay::assertRefunded('ORDER-1', Money::rupees(40))` | This much was refunded |
| `EPay::assertNotRefunded('ORDER-2')` | Nothing was refunded |

## In the browser

Set `EPAY_DEFAULT=fake` in local development to get a page with Approve, Decline and Cancel buttons. It is refused in production.

## With a sandbox

Keep `EPAY_MODE=sandbox`, add the provider's test keys and run:

```bash
php artisan epay:check --ping
```

This asks each provider about a payment that does not exist, which shows whether it answers and whether it rejects your keys. No payment is created.
