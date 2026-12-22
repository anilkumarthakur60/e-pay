<?php

use Anil\EPay\Drivers\Wallet\EsewaDriver;
use Anil\EPay\DTO\Customer;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\HmacSigner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const ESEWA_SECRET = '8gBm/:&EnhH.1/q';
const ESEWA_STATUS = 'https://rc.esewa.com.np/api/epay/transaction/status/*';

function esewa(array $overrides = []): EsewaDriver
{
    test()->configureDriver('esewa', array_merge(['product_code' => 'EPAYTEST', 'secret_key' => ESEWA_SECRET, 'mode' => 'sandbox'], $overrides));

    return app(EPayManager::class)->driver('esewa');
}

function esewaRequest(): PaymentRequest
{
    return new PaymentRequest(
        amount: Money::rupees(100),
        reference: 'ORDER-ES-1',
        description: 'Test order',
        customer: new Customer('Ram', 'ram@example.test', '9800000000'),
        taxAmount: Money::rupees(10),
    );
}

it('resolves from the manager with the right provider', function () {
    expect(esewa())->toBeInstanceOf(EsewaDriver::class)
        ->and(esewa()->name())->toBe(Provider::Esewa)
        ->and(esewa()->requiredConfig())->toBe(['product_code', 'secret_key']);
});

it('throws ConfigurationException when credentials are missing', function () {
    esewa(['secret_key' => null]);
})->throws(ConfigurationException::class, 'secret_key');

it('builds a form POST with breakdown, compact amounts and a valid signature', function () {
    $redirect = esewa()->initiate(esewaRequest());

    expect($redirect->method)->toBe('POST')
        ->and($redirect->url)->toBe('https://rc-epay.esewa.com.np/api/epay/main/v2/form')
        ->and($redirect->reference)->toBe('ORDER-ES-1')
        ->and($redirect->fields)->toMatchArray([
            'amount' => '100',
            'tax_amount' => '10',
            'total_amount' => '110',
            'transaction_uuid' => 'ORDER-ES-1',
            'product_code' => 'EPAYTEST',
            'product_service_charge' => '0',
            'product_delivery_charge' => '0',
            'success_url' => 'https://shop.test/epay/callback/esewa',
            'failure_url' => 'https://shop.test/epay/cancel/esewa',
            'signed_field_names' => 'total_amount,transaction_uuid,product_code',
        ]);

    $expected = base64_encode(hash_hmac('sha256', 'total_amount=110,transaction_uuid=ORDER-ES-1,product_code=EPAYTEST', ESEWA_SECRET, true));
    expect($redirect->fields['signature'])->toBe($expected);
});

it('uses the live form endpoint in live mode and honours per-request URLs', function () {
    $req = esewaRequest()->with(['successUrl' => 'https://shop.test/ok', 'failureUrl' => 'https://shop.test/ko']);
    $redirect = esewa(['mode' => 'live'])->initiate($req);

    expect($redirect->url)->toBe('https://epay.esewa.com.np/api/epay/main/v2/form')
        ->and($redirect->fields['success_url'])->toBe('https://shop.test/ok')
        ->and($redirect->fields['failure_url'])->toBe('https://shop.test/ko');
});

it('rejects a transaction_uuid with characters eSewa does not allow', function () {
    // Official rule (developer.esewa.com.np/pages/Epay): "Supports alphanumeric and hyphen(-) only".
    try {
        esewa()->initiate(PaymentRequest::make(Money::rupees(100), 'ORDER_ES_1'));
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->providerCode)->toBe('invalid_reference');
    }
});

it('matches the eSewa documentation signature vector', function () {
    // Official docs pair (developer.esewa.com.np/pages/Epay + /pages/Test-credentials): secret 8gBm/:&EnhH.1/q,
    // message total_amount=100,transaction_uuid=11-201-13,product_code=EPAYTEST.
    // Note: the signature printed in eSewa's docs ("4Ov7pCI1...") is NOT what HMAC-SHA256 yields for this pair
    // (re-checked 2026-10 against both key spellings on the official pages); the value below is the real digest.
    $message = 'total_amount=100,transaction_uuid=11-201-13,product_code=EPAYTEST';
    $signature = HmacSigner::sha256(ESEWA_SECRET)->base64($message);

    expect($signature)->toBe('5DZywcrTKD0gia/rsSMcrRHmJl+4Tbol6S+lWgdJ94E=')
        ->and($signature)->toBe(base64_encode(hash_hmac('sha256', $message, ESEWA_SECRET, true)));

    $redirect = esewa()->initiate(PaymentRequest::make(Money::rupees(100), '11-201-13'));
    expect($redirect->fields['signature'])->toBe('5DZywcrTKD0gia/rsSMcrRHmJl+4Tbol6S+lWgdJ94E=');
});

it('parses a signed success callback without marking it verified', function () {
    $payload = jsonFixture('wallet/esewa/callback_success.json');

    $result = esewa()->handleCallback($payload);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-ES-1')
        ->and($result->providerReference)->toBe('000AWEO')
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->raw['status'])->toBe('COMPLETE')
        ->and(esewa()->referenceFromCallback($payload))->toBe('ORDER-ES-1');
});

it('throws InvalidSignatureException on a tampered callback', function () {
    $decoded = jsonFixture('wallet/esewa/callback_decoded.json');
    $decoded['total_amount'] = '999.0';

    esewa()->handleCallback(['data' => base64_encode(json_encode($decoded))]);
})->throws(InvalidSignatureException::class);

it('throws InvalidSignatureException when the signature is missing', function () {
    $decoded = jsonFixture('wallet/esewa/callback_decoded.json');
    unset($decoded['signature']);

    esewa()->handleCallback(['data' => base64_encode(json_encode($decoded))]);
})->throws(InvalidSignatureException::class);

it('returns CANCELLED for the empty failure_url callback', function () {
    $result = esewa()->handleCallback([]);

    expect($result->status)->toBe(PaymentStatus::Cancelled)
        ->and($result->verified)->toBeFalse()
        ->and(esewa()->referenceFromCallback([]))->toBeNull();
});

it('verifies against the status API with product_code, total_amount and transaction_uuid', function () {
    Http::fake([ESEWA_STATUS => Http::response(jsonFixture('wallet/esewa/status_complete.json'))]);

    $result = esewa()->verify('ORDER-ES-1', Money::rupees(110));

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->toBe('0001QWE')
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->paidAt)->not->toBeNull();

    Http::assertSent(fn (Request $r) => $r->method() === 'GET'
        && str_starts_with($r->url(), 'https://rc.esewa.com.np/api/epay/transaction/status/')
        && $r['product_code'] === 'EPAYTEST'
        && $r['total_amount'] === '110'
        && $r['transaction_uuid'] === 'ORDER-ES-1');
});

it('maps every native status', function (string $file, PaymentStatus $expected) {
    Http::fake([ESEWA_STATUS => Http::response(jsonFixture("wallet/esewa/status_{$file}.json"))]);

    $result = esewa()->verify('ORDER-ES-1', Money::rupees(110));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    ['complete', PaymentStatus::Completed],
    ['pending', PaymentStatus::Pending],
    ['full_refund', PaymentStatus::Refunded],
    ['partial_refund', PaymentStatus::PartiallyRefunded],
    ['ambiguous', PaymentStatus::Ambiguous],
    ['not_found', PaymentStatus::NotFound],
    ['canceled', PaymentStatus::Cancelled],
]);

it('throws AmountMismatchException when the paid amount differs', function () {
    Http::fake([ESEWA_STATUS => Http::response(jsonFixture('wallet/esewa/status_complete.json'))]);

    esewa()->verify('ORDER-ES-1', Money::rupees(999));
})->throws(AmountMismatchException::class);

it('compares amounts numerically with 2-decimal tolerance', function () {
    $fx = jsonFixture('wallet/esewa/status_complete.json');
    $fx['total_amount'] = '110.00';
    Http::fake([ESEWA_STATUS => Http::response($fx)]);

    expect(esewa()->verify('ORDER-ES-1', Money::rupees('110'))->status)->toBe(PaymentStatus::Completed);
});

it('resolves the total amount from the callback context when no expected amount is given', function () {
    Http::fake([ESEWA_STATUS => Http::response(jsonFixture('wallet/esewa/status_complete.json'))]);

    $result = esewa()->verify('ORDER-ES-1', null, ['callback' => jsonFixture('wallet/esewa/callback_success.json')]);

    expect($result->status)->toBe(PaymentStatus::Completed);
    Http::assertSent(fn (Request $r) => $r['total_amount'] === '110');
});

it('resolves the total amount from context[amount] (paisa) and context[provider_amount] (rupees)', function () {
    Http::fake([ESEWA_STATUS => Http::response(jsonFixture('wallet/esewa/status_pending.json'))]);

    esewa()->verify('ORDER-ES-1', null, ['amount' => 11000]);
    esewa()->verify('ORDER-ES-1', null, ['provider_amount' => '110.0']);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => $r['total_amount'] === '110');
});

it('throws GatewayException when no amount can be resolved for the status call', function () {
    Http::fake();

    esewa()->verify('ORDER-ES-1');
})->throws(GatewayException::class, 'total amount');

it('throws GatewayException on the documented status-API error envelope', function () {
    // developer.esewa.com.np/pages/Epay: on timeout the API answers {"code": 0, "error_message": "Service is currently unavailable"}
    Http::fake([ESEWA_STATUS => Http::response(['code' => 0, 'error_message' => 'Service is currently unavailable'])]);

    try {
        esewa()->verify('ORDER-ES-1', Money::rupees(110));
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('Service is currently unavailable')->and($e->providerCode)->toBe('0');
    }
});

it('throws GatewayException on a non-JSON status response', function () {
    Http::fake([ESEWA_STATUS => Http::response('<html>oops</html>', 502)]);

    esewa()->verify('ORDER-ES-1', Money::rupees(110));
})->throws(GatewayException::class);

it('status() delegates to verify without asserting the amount', function () {
    Http::fake([ESEWA_STATUS => Http::response(jsonFixture('wallet/esewa/status_complete.json'))]);

    $result = esewa()->status('ORDER-ES-1', ['amount' => 11000]);

    expect($result->status)->toBe(PaymentStatus::Completed)->and($result->verified)->toBeTrue();
});
