<?php

use Anil\EPay\Drivers\Card\SctDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Http;

const SCT_SECRET = 'sct-secret';

function sct(array $extra = []): SctDriver
{
    test()->configureDriver('sct', array_merge([
        'merchant_id' => 'M100',
        'secret_key' => SCT_SECRET,
    ], $extra));

    return app(EPayManager::class)->driver('sct');
}

/** Reference checksum: hex HMAC-SHA256 of the listed values joined by "|". */
function sctChecksum(array $values, string $secret = SCT_SECRET): string
{
    return hash_hmac('sha256', implode('|', $values), $secret);
}

function sctCallback(array $overrides = [], string $secret = SCT_SECRET): array
{
    $p = array_merge(jsonFixture('card/sct/callback_success.json'), $overrides);
    $p['checksum'] = sctChecksum(['M100', $p['order_id'], $p['txn_id'], $p['status'], $p['amount']], $secret);

    return $p;
}

function sctStatusResponse(array $overrides = []): array
{
    $r = array_merge(jsonFixture('card/sct/status_success.json'), $overrides);
    $r['checksum'] = sctChecksum(['M100', $r['order_id'], $r['txn_id'], $r['status'], $r['amount']]);

    return $r;
}

// ------------------------------------------------------------------ config

it('resolves from config', function () {
    expect(sct())->toBeInstanceOf(SctDriver::class)
        ->and(sct()->name())->toBe(Provider::Sct)
        ->and(sct()->requiredConfig())->toBe(['merchant_id', 'secret_key']);
});

it('throws ConfigurationException without a secret', function () {
    sct(['secret_key' => null]);
})->throws(ConfigurationException::class, 'secret_key');

// ------------------------------------------------------------------ initiate

it('builds a checksummed POST to the hosted page with the amount in paisa', function () {
    $redirect = sct()->initiate(new PaymentRequest(Money::rupees(100.5), 'ORDER-1', 'Test order'));
    $f = $redirect->fields;

    expect($redirect->method)->toBe('POST')
        ->and($redirect->url)->toBe('https://sandbox.sct.com.np/epay/pay')
        ->and($redirect->reference)->toBe('ORDER-1')
        ->and($f['merchant_id'])->toBe('M100')
        ->and($f['order_id'])->toBe('ORDER-1')
        ->and($f['amount'])->toBe('10050')
        ->and($f['currency'])->toBe('NPR')
        ->and($f['description'])->toBe('Test order')
        ->and($f['return_url'])->toBe('https://shop.test/epay/callback/sct')
        ->and($f['cancel_url'])->toBe('https://shop.test/epay/cancel/sct')
        ->and($f['checksum'])->toBe(sctChecksum(['M100', 'ORDER-1', '10050', 'https://shop.test/epay/callback/sct']));
});

it('uses live endpoints and endpoint overrides', function () {
    expect(sct(['mode' => 'live', 'allow_live' => true])->initiate(PaymentRequest::make(Money::rupees(1), 'ORDER-2'))->url)
        ->toBe('https://epay.sct.com.np/pay')
        ->and(sct(['endpoint_override' => ['pay' => 'https://uat.sct.example/pay']])->initiate(PaymentRequest::make(Money::rupees(1), 'ORDER-2'))->url)
        ->toBe('https://uat.sct.example/pay');
});

// ------------------------------------------------------------------ callback

it('accepts a callback with a valid checksum as a provisional result', function () {
    $result = sct()->handleCallback(sctCallback());

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-1')
        ->and($result->providerReference)->toBe('SCT-TXN-1001')
        ->and($result->amount->paisa)->toBe(10000)
        ->and($result->meta['card_type'])->toBe('VISA');
});

it('rejects a callback with an invalid checksum', function () {
    $payload = sctCallback();
    $payload['amount'] = '1';
    sct()->handleCallback($payload);
})->throws(InvalidSignatureException::class);

it('rejects a callback signed with another secret', function () {
    sct()->handleCallback(sctCallback(secret: 'other'));
})->throws(InvalidSignatureException::class);

it('rejects a callback without a checksum', function () {
    $payload = jsonFixture('card/sct/callback_success.json');
    sct()->handleCallback($payload);
})->throws(InvalidSignatureException::class);

it('maps callback statuses', function (string $native, PaymentStatus $expected) {
    expect(sct()->handleCallback(sctCallback(['status' => $native]))->status)->toBe($expected);
})->with([
    ['SUCCESS', PaymentStatus::Completed],
    ['FAILED', PaymentStatus::Failed],
    ['PENDING', PaymentStatus::Pending],
    ['CANCELLED', PaymentStatus::Cancelled],
    ['success', PaymentStatus::Completed],
    ['UNKNOWN', PaymentStatus::Ambiguous],
]);

it('extracts the merchant reference from a callback', function () {
    expect(sct()->referenceFromCallback(['order_id' => 'ORDER-5']))->toBe('ORDER-5')
        ->and(sct()->referenceFromCallback([]))->toBeNull();
});

// ------------------------------------------------------------------ verify

it('verifies through the status API', function () {
    Http::fake(['sandbox.sct.com.np/epay/status' => Http::response(sctStatusResponse())]);

    $result = sct()->verify('ORDER-1', Money::rupees(100));

    Http::assertSent(fn ($r) => $r->url() === 'https://sandbox.sct.com.np/epay/status'
        && $r->method() === 'POST'
        && $r->data() === ['merchant_id' => 'M100', 'order_id' => 'ORDER-1', 'checksum' => sctChecksum(['M100', 'ORDER-1'])]);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->toBe('SCT-TXN-1001')
        ->and($result->amount->paisa)->toBe(10000)
        ->and($result->paidAt?->format('Y-m-d H:i:s'))->toBe('2026-01-01 12:03:21')
        ->and($result->message)->toBe('Approved');
});

it('maps every status from the status API', function (string $native, PaymentStatus $expected) {
    Http::fake(['sandbox.sct.com.np/*' => Http::response(sctStatusResponse(['status' => $native]))]);
    $result = sct()->verify('ORDER-1');

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    ['SUCCESS', PaymentStatus::Completed],
    ['FAILED', PaymentStatus::Failed],
    ['PENDING', PaymentStatus::Pending],
    ['CANCELLED', PaymentStatus::Cancelled],
    ['NOT_FOUND', PaymentStatus::NotFound],
]);

it('rejects a status response with a bad checksum', function () {
    $r = sctStatusResponse();
    $r['amount'] = '1';
    Http::fake(['sandbox.sct.com.np/*' => Http::response($r)]);
    sct()->verify('ORDER-1');
})->throws(InvalidSignatureException::class);

it('accepts a status response without a checksum', function () {
    Http::fake(['sandbox.sct.com.np/*' => Http::response(jsonFixture('card/sct/status_success.json'))]);
    expect(sct()->verify('ORDER-1', Money::rupees(100))->status)->toBe(PaymentStatus::Completed);
});

it('throws AmountMismatchException when the amount differs', function () {
    Http::fake(['sandbox.sct.com.np/*' => Http::response(sctStatusResponse())]);
    sct()->verify('ORDER-1', Money::rupees(999));
})->throws(AmountMismatchException::class);

it('throws GatewayException on HTTP or malformed responses', function () {
    Http::fake(['sandbox.sct.com.np/*' => Http::response(['message' => 'bad merchant'], 400)]);
    sct()->verify('ORDER-1');
})->throws(GatewayException::class, 'bad merchant');

it('throws GatewayException when status is missing', function () {
    Http::fake(['sandbox.sct.com.np/*' => Http::response(['ok' => true])]);
    sct()->verify('ORDER-1');
})->throws(GatewayException::class, 'missing "status"');
