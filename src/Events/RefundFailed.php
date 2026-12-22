<?php

namespace Anil\EPay\Events;

use Anil\EPay\DTO\RefundResult;
use Anil\EPay\Models\Transaction;

class RefundFailed
{
    public function __construct(
        public readonly RefundResult $result,
        public readonly ?Transaction $transaction = null,
    ) {}
}
