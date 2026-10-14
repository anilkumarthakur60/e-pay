<?php

namespace Anil\EPay\Exceptions;

class TransactionNotFoundException extends EPayException
{
    public static function for(string $reference): self
    {
        return new self("Transaction [{$reference}] was not found.");
    }
}
