# QR guide

```php
$qr = EPay::qr(PaymentRequest::make(Money::rupees(100), 'ORDER-1'), 'fonepay');
```

Use the QR status route or Laravel Echo for browser updates. Providers that do not report an amount mark successful QR results as `amount_unverified`.
