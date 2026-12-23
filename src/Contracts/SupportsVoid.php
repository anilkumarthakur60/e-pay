<?php

namespace Anil\EPay\Contracts;

use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\DTO\RefundResult;

interface SupportsVoid
{
    /**
     * Cancel a whole payment before the provider settles it, so the customer is never charged.
     * Throw when the outcome is unknown; return a failed result only when nothing was voided.
     */
    public function void(RefundRequest $request): RefundResult;
}
