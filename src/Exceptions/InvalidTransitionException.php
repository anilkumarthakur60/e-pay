<?php

namespace Anil\EPay\Exceptions;

use Anil\EPay\Enums\PaymentStatus;

class InvalidTransitionException extends EPayException
{
    public static function for(string $reference, PaymentStatus $from, PaymentStatus $to): self
    {
        return new self("Transaction [{$reference}] cannot move from [{$from->value}] to [{$to->value}].");
    }
}
