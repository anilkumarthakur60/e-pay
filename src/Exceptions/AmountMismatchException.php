<?php

namespace Anil\EPay\Exceptions;

use Anil\EPay\DTO\Money;

class AmountMismatchException extends EPayException
{
    public function __construct(
        public readonly Money $expected,
        public readonly ?Money $actual,
        public readonly string $reference,
    ) {
        parent::__construct(sprintf(
            'Amount mismatch for [%s]: expected %s, provider reported %s.',
            $reference,
            $expected,
            $actual ? (string) $actual : 'nothing',
        ));
    }
}
