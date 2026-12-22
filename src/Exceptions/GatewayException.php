<?php

namespace Anil\EPay\Exceptions;

use Anil\EPay\Support\Redactor;
use Throwable;

class GatewayException extends EPayException
{
    public readonly array $raw;

    public readonly ?int $httpStatus;

    public function __construct(
        string $message,
        public readonly ?string $providerCode = null,
        array $raw = [],
        ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        $this->raw = Redactor::redact($raw);
        $this->httpStatus = $httpStatus;
        parent::__construct($message, 0, $previous);
    }
}
