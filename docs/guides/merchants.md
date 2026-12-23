# Several merchants in one application

Use this when each shop on your platform is paid into its own provider account. If all money goes to your own account, you don't need it.

## Tell the package where the credentials are

In a service provider's `boot()` method:

```php
EPay::resolveMerchantUsing(function (string $merchant, string $driver): ?array {
    return Shop::where('key', $merchant)->first()?->paymentSettings($driver);
    // for Khalti: ['secret_key' => '...', 'mode' => 'live']
});
```

Return the same keys as `config/epay.php` uses for that driver, or `null` when the shop does not offer it. Store these secrets encrypted.

## Start a payment

```php
return EPay::checkout($request, 'khalti', $order, merchant: 'shop-7');
```

The merchant key may contain letters, digits, `-` and `_`, up to 64 characters. It is stored on the payment, so `EPay::confirm()`, `EPay::refund()`, rechecks and webhook replays use the right account by themselves. `EPay::available($amount, merchant: 'shop-7')` lists what the shop can offer.

Return and webhook addresses include the merchant: `/epay/callback/khalti/shop-7` and `/epay/webhook/nicasia/shop-7`. Give these to a provider that asks for fixed addresses.

## What protects each account

- A missing credential raises `ConfigurationException`. It is never filled in from your own account.
- A callback or webhook that arrives at another merchant's address is refused.
- Drivers built for a merchant are never cached.
- Merchant settings cannot change the driver, its endpoints, or allow an unverified driver in live mode.
