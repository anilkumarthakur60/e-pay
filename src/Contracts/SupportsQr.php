<?php

namespace Anil\EPay\Contracts;

use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\QrPayload;

interface SupportsQr
{
    public function generateQr(PaymentRequest $request): QrPayload;
}
