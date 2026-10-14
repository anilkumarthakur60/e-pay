<?php

namespace Anil\EPay\Exceptions;

class UnsupportedOperationException extends EPayException
{
    public static function for(string $driver, string $operation): self
    {
        return new self("Driver [{$driver}] does not support [{$operation}].");
    }
}
