<?php

namespace Anil\EPay\Events;

use Anil\EPay\DTO\RefundResult;
use Anil\EPay\Models\Transaction;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class RefundProcessed
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly RefundResult $result,
        public readonly ?Transaction $transaction = null,
    ) {}
}
