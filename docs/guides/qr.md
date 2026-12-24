# QR guide

```php
$qr = EPay::qr(PaymentRequest::make(Money::rupees(100), 'ORDER-1'), 'fonepay');
```

Send the customer to `/epay/qr/{reference}`, or use the QR status route or Laravel Echo in your own page.

The page asks for the status every few seconds. With Fonepay it also listens to Fonepay's websocket, so it reacts at once when the customer pays. The message is only a signal: the server still asks Fonepay before the payment changes. If your site sends a Content Security Policy, allow Fonepay's `wss:` host in `connect-src`; without it the page still works, a little slower.

## Providers that do not report an amount

MyPay, Nabil Bank and Fonepay QR confirm that a payment succeeded but not how much was paid. These payments complete, with `meta['amount_unverified']` set to `true` on both the result and the stored transaction. The risk is that the package cannot detect a wrong amount, so for high-value orders check the flag in your `PaymentSucceeded` listener and compare with the provider's report before delivering.

If any other provider reports success without an amount, the payment stays `ambiguous` and is rechecked.
