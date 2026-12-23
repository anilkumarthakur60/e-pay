# QR guide

```php
$qr = EPay::qr(PaymentRequest::make(Money::rupees(100), 'ORDER-1'), 'fonepay');
```

Use the QR status route or Laravel Echo for browser updates. 
## Providers that do not report an amount

MyPay and Fonepay QR confirm that a payment succeeded but not how much was paid. These payments complete, with `meta['amount_unverified']` set to `true` on both the result and the stored transaction. The risk is that the package cannot detect a wrong amount, so for high-value orders check the flag in your `PaymentSucceeded` listener and compare with the provider's report before delivering.

If any other provider reports success without an amount, the payment stays `ambiguous` and is rechecked.
