<?php

namespace Anil\EPay\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array initiateTransaction(int|float $amount, string $purchaseOrderId, string $purchaseOrderName, array $customerInfo)
 * @method static array verifyTransaction(string $pidx)
 *
 * @see \App\Service\Khalti
 */
class Khalti extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'khalti';
    }
}
