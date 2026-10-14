<?php

namespace Anil\EPay\Contracts;

use Anil\EPay\DTO\PaymentResult;
use Illuminate\Http\Request;

interface SupportsWebhook
{
    public function verifyWebhookSignature(Request $request): bool;

    public function handleWebhook(Request $request): PaymentResult;
}
