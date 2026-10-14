<?php

namespace Anil\EPay\Exceptions;

use Throwable;

class GatewayException extends EPayException
{
    public function __construct(
        string $message,
        public readonly ?string $providerCode = null,
        public readonly array $raw = [],
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
