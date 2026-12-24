<?php

namespace Anil\EPay\DTO;

use Carbon\CarbonInterface;

final class QrPayload
{
    public function __construct(
        public readonly string $reference,
        public readonly string $qrString,
        public readonly ?string $imageDataUri = null,
        public readonly ?string $providerReference = null,
        public readonly ?CarbonInterface $expiresAt = null,
        public readonly array $raw = [],
        /** Where the provider announces the payment. The QR page listens there and then asks the provider as usual. */
        public readonly ?string $webSocketUrl = null,
    ) {}
}
