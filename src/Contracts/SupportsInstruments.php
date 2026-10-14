<?php

namespace Anil\EPay\Contracts;

use Anil\EPay\DTO\Instrument;

interface SupportsInstruments
{
    /** @return Instrument[] */
    public function instruments(): array;
}
