<?php

namespace Anil\EPay\Exceptions;

class ReferenceAlreadyUsedException extends EPayException
{
    public static function for(string $reference): self
    {
        return new self("Payment reference [{$reference}] has already been used and cannot be reused.");
    }
}
