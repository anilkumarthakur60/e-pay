<?php

namespace Anil\EPay\DTO;

/** A payment instrument offered by an aggregator (e.g. NPS lists banks, wallets, cards). */
final class Instrument
{
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly ?string $type = null,
        public readonly ?string $logoUrl = null,
        public readonly array $raw = [],
    ) {}
}
