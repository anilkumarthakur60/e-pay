<?php

namespace Anil\EPay\Contracts;

interface KhaltiInterface
{
    /**
     * @return mixed
     */
    public function initiateTransaction(int|float $amount, string $purchaseOrderId, string $purchaseOrderName, array $customerInfo): array;

    public function verifyTransaction(string $pidx): array;
}
