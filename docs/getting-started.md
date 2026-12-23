# Getting started

You need PHP 8.2 or later and Laravel 12 or 13. Laravel 13 needs PHP 8.3 or later.

::: warning Check your provider first
Some providers are confirmed against official documents and others are not. See [support by provider](provider-support.md) before you plan a launch.
:::

## Install

```bash
composer require anil/e-pay
php artisan epay:install --migrate
```

eSewa's public sandbox credentials are the defaults, so you can try it without an account. For other providers, add the keys listed on their page to `.env`, then check them:

```bash
php artisan epay:check
```

## Start a payment

```php
use Anil\EPay\DTO\{Customer, Money, PaymentRequest};
use Anil\EPay\Facades\EPay;

public function pay(Order $order)
{
    $request = new PaymentRequest(
        amount: Money::rupees($order->total),
        reference: EPay::newReference('esewa'),
        description: "Order {$order->number}",
        customer: new Customer($order->name, $order->email, $order->phone),
    );

    return EPay::checkout($request, 'esewa', $order);
}
```

Return the result from your controller. It redirects the customer, or posts a form for providers that need one.

Use a new reference for every attempt. `newReference()` makes one the provider accepts.

## Act when it is paid

The package receives the customer's return, asks the provider, stores the result and fires an event:

```php
use Anil\EPay\Events\PaymentSucceeded;
use Illuminate\Support\Facades\Event;

Event::listen(PaymentSucceeded::class, function (PaymentSucceeded $event) {
    $order = $event->transaction->payable;   // the model you passed to checkout()
    $order->markPaid($event->result->providerReference);
});
```

Do the work here and not on the return page: a customer can pay and close the browser before coming back.

Tell the package where to send the customer afterwards. `reference` and `status` are added to the address:

```env
EPAY_SUCCESS_URL=https://shop.example/thank-you
EPAY_FAILURE_URL=https://shop.example/payment-failed
```

## Follow up unclear payments

Some payments have no answer yet when the customer returns. Run a queue worker, and schedule this in `routes/console.php`:

```php
Schedule::command('epay:recheck')->everyFiveMinutes();
```

## Let the customer choose

```blade
@include('epay::payment-methods', ['methods' => EPay::available(Money::rupees(1500))])
```

`available()` returns the providers you have configured that accept the amount. The view adds a `payment_method` field to your form.

## Next

- [Test your checkout](guides/testing.md)
- [Refund a payment](guides/refunds.md)
- [Go live](production.md)
- Complete examples: [order, retry and refund](https://github.com/anilkumarthakur60/e-pay/tree/main/examples/order-payment), [Livewire](https://github.com/anilkumarthakur60/e-pay/tree/main/examples/livewire), [Inertia](https://github.com/anilkumarthakur60/e-pay/tree/main/examples/inertia)
