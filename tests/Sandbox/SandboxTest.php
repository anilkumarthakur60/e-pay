<?php

/*
 * Calls the real provider sandboxes. Not part of the normal suites:
 *
 *     vendor/bin/pest tests/Sandbox
 *
 * Credentials come from the usual environment variables. A provider without them is skipped.
 */

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Transaction;
use Illuminate\Support\Facades\Http;

function needsEnv(string ...$names): void
{
    foreach ($names as $name) {
        if (! getenv($name)) {
            test()->markTestSkipped("Set {$name} to run this test.");
        }
    }
}

it('eSewa accepts the signed form and knows nothing about an unpaid payment', function () {
    // The driver's defaults are the test credentials eSewa publishes.
    $reference = EPay::newReference('esewa', 'SBX-');
    $redirect = EPay::checkout(PaymentRequest::make(Money::rupees(10), $reference), 'esewa');

    $page = Http::asForm()->timeout(30)->post($redirect->url, $redirect->fields);
    expect($page->status())->toBeLessThan(400)->and($page->body())->not->toContain('ES104'); // invalid signature

    expect(EPay::confirm($reference)->status)->toBeIn([PaymentStatus::NotFound, PaymentStatus::Pending, PaymentStatus::Initiated]);
});

it('Khalti starts a payment and reports it as unpaid', function () {
    needsEnv('KHALTI_SECRET_KEY');
    $reference = EPay::newReference('khalti', 'SBX-');

    $redirect = EPay::checkout(PaymentRequest::make(Money::rupees(10), $reference), 'khalti');

    expect($redirect->url)->toContain('khalti.com')->and(Transaction::sole()->provider_reference)->not->toBeEmpty()
        ->and(EPay::confirm($reference)->status)->toBeIn([PaymentStatus::Initiated, PaymentStatus::Pending]);
});

it('Fonepay accepts the signed redirect', function () {
    needsEnv('FONEPAY_PID', 'FONEPAY_SECRET_KEY');

    $redirect = EPay::checkout(PaymentRequest::make(Money::rupees(10), EPay::newReference('fonepay', 'SBX-')), 'fonepay');
    $page = Http::timeout(30)->get($redirect->url, $redirect->fields);

    expect($page->status())->toBeLessThan(400);
});
