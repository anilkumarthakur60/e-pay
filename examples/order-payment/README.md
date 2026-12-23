# Order payment example

An order a customer can pay, retry after a failure, and staff can refund. The package's own tests run this code.

1. Copy `app`, `database` and `resources` into a Laravel application that has login, and add the routes from `routes/web.php` to yours.
2. Laravel finds the listener in `app/Listeners` by itself. Say who may refund, in `AppServiceProvider::boot()`:

   ```php
   Gate::define('refund-orders', fn (User $user) => $user->is_admin);
   ```

3. Run `php artisan epay:install --migrate`.
4. Create an order and open `/orders/{id}`:

   ```php
   Order::create(['user_id' => 1, 'number' => 'INV-1', 'total_paisa' => 150000]);
   ```

Set `EPAY_SUCCESS_URL` and `EPAY_FAILURE_URL` to pages of yours; the customer arrives there with `?reference=&status=`.

| Part | Where |
|---|---|
| Start or retry a payment | `OrderPaymentController::pay()`: every attempt has a new reference |
| Mark the order paid | `MarkOrderPaid`, from the `PaymentSucceeded` event, never from the browser's return |
| Refund some or all | `OrderPaymentController::refund()` |

If a customer pays two attempts, `DuplicatePayment` fires so you can refund one. See the [retry guide](https://github.com/anilkumarthakur60/e-pay/blob/main/docs/guides/retries.md).
