# Small order payment example

```php
// app/Models/Order.php
use Anil\EPay\Concerns\HasPayments;

class Order extends Model
{
    use HasPayments;
}
```

```php
// app/Http/Controllers/OrderPaymentController.php
use Anil\EPay\DTO\Customer;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Facades\EPay;

public function pay(Order $order)
{
    return EPay::checkout(
        new PaymentRequest(
            amount: Money::paisa($order->total_paisa),
            reference: $order->number,
            description: 'Order '.$order->number,
            customer: new Customer(
                name: $order->customer_name,
                email: $order->customer_email,
            ),
        ),
        'esewa',
        $order,
    );
}
```

Listen for `PaymentSucceeded`, then mark the order paid. Use `EPay::refund($order->number, Money::rupees(...))` for partial refunds and retry pending payments through `epay:recheck`.
