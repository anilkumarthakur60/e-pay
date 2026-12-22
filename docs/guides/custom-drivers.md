# Custom driver guide

Generate a starting point:

```bash
php artisan epay:make-driver AcmePay
```

Register the implementation:

```php
EPay::extend('acme', fn ($app, $config, $global) => new AcmePayDriver($config, $global));
```

Run `Anil\EPay\Testing\PaymentGatewayContract` for reusable initiate/callback contract coverage.
