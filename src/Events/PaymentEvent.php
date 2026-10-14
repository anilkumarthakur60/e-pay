<?php

namespace Anil\EPay\Events;

use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Models\Transaction;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

abstract class PaymentEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly PaymentResult $result,
        public readonly ?Transaction $transaction = null,
    ) {}
}
