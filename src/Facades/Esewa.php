<?php

namespace Anil\EPay\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array initiateTransaction(array $initiateTransaction)
 * @method static array verifyTransaction(array $khaltiVerifyTransaction)
 * @method static array merchantTransaction()
 * @method static array transactionDetail(array $idx)
 * @method static array paymentStatus(array $khaltiPaymentStatus)
 *
 * @uses \App\Service\Khalti
 */
class Esewa extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'esewa';
    }
}
