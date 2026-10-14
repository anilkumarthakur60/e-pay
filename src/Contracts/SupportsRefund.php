<?php

namespace Anil\EPay\Contracts;

use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\DTO\RefundResult;

interface SupportsRefund
{
    public function refund(RefundRequest $request): RefundResult;
}
