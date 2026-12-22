# छिटो सुरु

```bash
composer require anil/e-pay
php artisan epay:install --migrate
```

```php
use Anil\EPay\Facades\EPay;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;

$redirect = EPay::checkout(
    PaymentRequest::make(Money::rupees(100), 'ORDER-1'),
    'esewa',
);

return $redirect;
```

भुक्तानी प्रमाणित गर्नु अघि सन्देशलाई पूरा भएको मान्नुहोस्। सर्भरमा `EPay::confirm($reference)` प्रयोग गरेर भुक्तानी पुनः जाँच गर्नुहोस्।
