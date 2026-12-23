<?php

namespace Anil\EPay\DTO;

use Carbon\CarbonInterface;

/** One payment in a provider's settlement file or report. */
final class SettlementRow
{
    public function __construct(
        public readonly ?string $reference,
        public readonly ?string $providerReference,
        public readonly Money $amount,
        public readonly ?Money $fee = null,
        public readonly ?Money $net = null,
        public readonly ?CarbonInterface $settledAt = null,
        public readonly ?int $line = null,
    ) {}
}
