<?php

namespace Anil\EPay\Exceptions;

class ConfigurationException extends EPayException
{
    public static function missing(string $driver, array $keys): self
    {
        return new self(sprintf('Driver [%s] is missing required config: %s', $driver, implode(', ', $keys)));
    }

    public static function unknownDriver(string $name): self
    {
        return new self("Payment driver [{$name}] is not configured.");
    }
}
