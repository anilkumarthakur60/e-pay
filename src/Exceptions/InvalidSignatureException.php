<?php

namespace Anil\EPay\Exceptions;

class InvalidSignatureException extends EPayException
{
    public static function for(string $driver): self
    {
        return new self("Signature verification failed for driver [{$driver}].");
    }
}
