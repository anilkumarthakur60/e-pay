<?php

namespace Anil\EPay\DTO;

use Anil\EPay\Enums\Provider;

final class RefundResult
{
    public function __construct(
        public readonly bool $success,
        public readonly Provider|string $provider,
        public readonly string $reference,
        public readonly ?string $refundReference = null,
        public readonly ?Money $amount = null,
        public readonly ?string $message = null,
        public readonly array $raw = [],
    ) {}
}
