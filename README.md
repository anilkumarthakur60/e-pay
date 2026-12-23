# e-pay — Nepal payment gateways for Laravel

One driver-based API for every web payment channel in Nepal:

| Channel | Providers |
|---|---|
| Wallets | eSewa, Khalti, IME Pay, Prabhu Pay, CellPay, Namaste Pay, CG Pay, QPay, MyPay, MOCO, Hamro Pay, PayWell, iPay |
| Bank account / QR | connectIPS, Fonepay (redirect + Dynamic QR), NepalPay QR |
| Cards | Visa / Mastercard / UnionPay through Cybersource Secure Acceptance (confirmed for NIC Asia, Global IME, Laxmi Sunrise; other bank instances provided but unconfirmed), SCT, Nepal Payment Solution |

Verification status per provider is in `docs/verification-status.md`. Run `php artisan epay:drivers` to see which configured instances have endpoints confirmed against official documentation; the rest are marked "unverified endpoints" and must be checked against the provider's merchant kit before going live.

Every provider follows the same flow: **initiate → redirect → callback → server-side verify**. The callback is never trusted on its own.

Requires PHP 8.2+ and Laravel 12 or 13 (Laravel 13 needs PHP 8.3+).

## Install

```bash
composer require anil/e-pay
php artisan epay:install --migrate
```

Add credentials to `.env` (see `.env.example`). eSewa's sandbox credentials are the defaults, so it works with nothing configured.

```bash
php artisan epay:check     # validates config, PFX files, modes
php artisan epay:drivers   # lists instances, channels and capabilities
```

## Quick start

```php
use Anil\EPay\Facades\EPay;
use Anil\EPay\DTO\{PaymentRequest, Money, Customer};

// 1. Start a payment and send the user to the provider
public function pay(Order $order)
{
    $request = new PaymentRequest(
        amount: Money::rupees($order->total),
        reference: $order->number,                 // unique, ≤ 20 chars for connectIPS / Fonepay
        description: "Order {$order->number}",
        customer: new Customer($order->name, $order->email, $order->phone),
    );

    return EPay::checkout($request, 'khalti', $order);   // records the transaction and returns a redirect
}
```

`checkout()` returns a `PaymentRedirect` that is `Responsable`: return it from a controller and it either redirects (GET providers) or renders an auto-submitting form (POST providers).

### Completion

By default the package registers return routes:

| Route | Purpose |
|---|---|
| `GET/POST /epay/callback/{driver}` | provider success return. Parses the payload, verifies with the provider, persists, fires events, then redirects to `EPAY_SUCCESS_URL` or `EPAY_FAILURE_URL` with `?reference=&status=` |
| `GET/POST /epay/cancel/{driver}` | provider cancel return |
| `POST /epay/webhook/{driver}` | signed server-to-server notifications (drivers that support them) |

Listen for the outcome:

```php
use Anil\EPay\Events\PaymentSucceeded;

Event::listen(PaymentSucceeded::class, function (PaymentSucceeded $e) {
    $order = $e->transaction->payable;      // the model passed to checkout()
    $order->markPaid($e->result->providerReference);
});
```

Events: `PaymentInitiated`, `PaymentSucceeded`, `PaymentFailed`, `PaymentCancelled`, `PaymentPending`, `PaymentUnresolved`, `DuplicatePayment`, `RefundProcessed`, `RefundFailed`. Each fires once per state transition.

### Confirming manually

If you mount your own return routes, or want to re-check later:

```php
$result = EPay::confirm($reference);        // uses the stored driver + amount, persists, fires events
$result->isVerifiedSuccess();               // true only after a server-side verify
```

Pending or ambiguous results are re-verified automatically by the `RecheckPendingPayment` job with back-off (1m, 5m, 15m, 1h, 6h, 24h). Run `php artisan epay:recheck` from the scheduler for a safety net:

```php
$schedule->command('epay:recheck')->everyFiveMinutes();
```

Automatic rechecks need a running queue worker. The first is queued at checkout and they continue until the payment is resolved or all six are used; the payment is then left `ambiguous` for manual review. With the `sync` queue connection nothing is queued, so the scheduled `epay:recheck` command is the only recheck.

### References and limits

`EPay::newReference('connectips', 'INV-')` returns a unique reference the driver accepts. Checkout refuses a reference, amount or currency the provider would reject before anything is sent. Khalti's published limits are built in; set your own per driver in `config/epay.php`:

```php
'esewa' => [
    // ...
    'min_amount_paisa' => 1000,
    'max_amount_paisa' => 10000000,
],
```

## Choosing a driver

```php
EPay::driver('esewa');                 // by instance name
EPay::driver('nicasia');               // a Cybersource instance for NIC Asia cards
EPay::for(Provider::ConnectIps);       // by enum
```

Instance names come from `config/epay.php`. Several instances can share one implementation, for example every bank card gateway is a `cybersource` instance with its own keys.

## Low-level API

Every driver implements `Anil\EPay\Contracts\PaymentGateway`:

```php
$gateway  = EPay::driver('fonepay');
$redirect = $gateway->initiate($request);                       // PaymentRedirect
$hint     = $gateway->handleCallback($request->all());          // PaymentResult, verified = false
$result   = $gateway->verify($reference, Money::rupees(100), ['callback' => $request->all()]);
```

`verify()` throws `AmountMismatchException` when the provider reports a different amount, and every driver throws `InvalidSignatureException` on a tampered callback.

Optional capabilities: `SupportsRefund`, `SupportsWebhook`, `SupportsQr`, `SupportsInstruments`. Check with `$gateway->supports(Capability::Refund)` or `instanceof`.

## Testing your application

```php
EPay::fake();                                         // every driver becomes the fake driver
$this->post('/checkout');
EPay::assertInitiated('ORDER-1', fn ($req) => $req->amount->paisa === 10000);

FakeDriver::settle('ORDER-1', PaymentStatus::Completed);
EPay::confirm('ORDER-1');                             // fires PaymentSucceeded
```

In local development set `EPAY_DEFAULT=fake` to get an on-screen Approve / Decline / Cancel page instead of a real provider. The page is disabled in production.

## Adding a provider

```php
EPay::extend('mygateway', fn ($app, array $config, array $global) => new MyGatewayDriver($config, $global));
```

Extend `Anil\EPay\Drivers\AbstractDriver`, implement `name()`, `endpointMap()`, `requiredConfig()`, `initiate()`, `referenceFromCallback()`, `handleCallback()` and `verify()`, then add a config block whose `driver` key is `mygateway`.

## Security model

- Signatures on callbacks are always verified (timing-safe).
- A payment completes only from a result verified with the provider, and its amount must match the stored one. MyPay and Fonepay QR report no amount; those payments are marked `amount_unverified` (see the [QR guide](docs/guides/qr.md)).
- Transactions move forward only (an attacker cannot replay an old callback to flip a completed order).
- Secrets are redacted from every log line and stored payload.
- Endpoints are hard-coded per mode; a sandbox key can never hit a live URL.
- The `fake` and `log` drivers are refused when `APP_ENV=production` unless `allow_live` is set.

## Provider docs

See `docs/providers/` for credentials, sandbox access, and quirks per provider, and `requirement.md` for the full specification.

## Operations and support

- [Production checklist](docs/production.md)
- [Provider support status](docs/provider-support.md)
- [Troubleshooting](docs/troubleshooting.md)
- [Retry guide](docs/guides/retries.md)
- [Refund guide](docs/guides/refunds.md)
- [QR guide](docs/guides/qr.md)
- [Webhook guide](docs/guides/webhooks.md)
- [Custom driver guide](docs/guides/custom-drivers.md)

## License

MIT
