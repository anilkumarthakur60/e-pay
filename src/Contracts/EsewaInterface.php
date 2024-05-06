<?php

namespace Anil\EPay\Contracts;

interface EsewaInterface
{
    /**
     * @return mixed
     */
    public function initiateTransaction(int|float $amount, string $purchaseOrderId, string $purchaseOrderName, array $customerInfo): array;

    //token
    //amount
    public function verifyTransaction(array $data): array;

    public function merchantTransaction(): array;

    //idx
    public function transactionDetail(string $ids): array;

    //token
    //amount
    //idx
    public function paymentStatus(array $data): array;
}
