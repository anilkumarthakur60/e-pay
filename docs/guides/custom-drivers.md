# Custom driver guide

Generate a starting point:

```bash
php artisan epay:make-driver AcmePay
```

Register the implementation:

```php
EPay::extend('acme', fn ($app, $config, $global) => new AcmePayDriver($config, $global));
```

`supports()` reports every interface your driver implements, such as `SupportsRefund`. Override `capabilities()` when an operation also needs optional credentials.

## Test it against the contract

`GatewayContract` checks the rules every driver has to follow: it never trusts a forged callback, and never completes or refunds a payment without a clear answer from the provider. All requests are answered locally.

```php
use Anil\EPay\Facades\EPay;
use Anil\EPay\Testing\GatewayContract;

it('meets the gateway contract', fn (string $rule) => GatewayContract::check($rule, EPay::driver('mybank')))
    ->with(GatewayContract::rules());
```

Override `amountLimits()` if your provider publishes a minimum or maximum.
