<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Facades\EPay;

$sandboxEnabled = (bool) getenv('EPAY_SANDBOX_TESTS');

if (! $sandboxEnabled) {
    test('sandbox suite is opt-in', function () {
        expect(getenv('EPAY_SANDBOX_TESTS'))->toBeFalse();
    });

    return;
}

test('sandbox payment can be initiated', function () {
    $driver = (string) (getenv('EPAY_SANDBOX_DRIVER') ?: 'esewa');
    $reference = 'SANDBOX-'.time();
    $redirect = EPay::checkout(PaymentRequest::make(Money::rupees(10), $reference), $driver);

    expect($redirect->reference)->toBe($reference);
});
