<?php

namespace Anil\EPay\DTO;

final class RefundRequest
{
    public function __construct(
        public readonly string $reference,
        public readonly ?string $providerReference = null,
        public readonly ?Money $amount = null,   // null = full refund
        public readonly ?string $reason = null,
        public readonly array $meta = [],
    ) {}

    public function isPartial(): bool
    {
        return $this->amount !== null;
    }
}
