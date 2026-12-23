<?php

use Anil\EPay\Drivers\Wallet\PrabhuPayDriver;
use Anil\EPay\DTO\LineItem;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const PP_INITIATE = 'https://stageapi.prabhupay.com/api/EPayment/Initiate';
const PP_STATUS = 'https://stageapi.prabhupay.com/api/EPayment/CheckStatus';

function prabhupay(array $overrides = []): PrabhuPayDriver
{
    test()->configureDriver('prabhupay', array_merge(['merchant_id' => 'PPMERCHANT', 'password' => 'pp-secret', 'mode' => 'sandbox'], $overrides));

    return app(EPayManager::class)->driver('prabhupay');
}

function ppRequest(): PaymentRequest
{
    return new PaymentRequest(
        amount: Money::rupees(100),
        reference: 'ORDER-PP-1',
        description: 'Test order',
        taxAmount: Money::rupees(10),
        items: [new LineItem('SKU-1', 'Widget', Money::rupees(55), 2)],
    );
}

it('resolves from the manager with the right provider', function () {
    expect(prabhupay())->toBeInstanceOf(PrabhuPayDriver::class)
        ->and(prabhupay()->name())->toBe(Provider::PrabhuPay)
        ->and(prabhupay()->requiredConfig())->toBe(['merchant_id', 'password']);
});

it('throws ConfigurationException when credentials are missing', function () {
    prabhupay(['password' => '']);
})->throws(ConfigurationException::class, 'password');

it('initiates and returns the redirection URL', function () {
    Http::fake([PP_INITIATE => Http::response(jsonFixture('wallet/prabhupay/initiate_success.json'))]);

    $redirect = prabhupay()->initiate(ppRequest());

    expect($redirect->method)->toBe('GET')
        ->and($redirect->url)->toBe('https://stage.prabhupay.com/pay/abc123')
        ->and($redirect->reference)->toBe('ORDER-PP-1')
        ->and($redirect->providerReference)->toBe('PP-TXN-1');

    Http::assertSent(fn (Request $r) => $r->url() === PP_INITIATE && $r->method() === 'POST'
        && $r['merchantId'] === 'PPMERCHANT'
        && $r['password'] === 'pp-secret'
        && $r['totalAmount'] === '110.00'
        && $r['invoiceNo'] === 'ORDER-PP-1'
        && $r['returnUrl'] === 'https://shop.test/epay/callback/prabhupay'
        && $r['cancelUrl'] === 'https://shop.test/epay/cancel/prabhupay'
        && $r['productDetails'] === [['name' => 'Widget', 'quantity' => 2, 'price' => '55.00', 'amount' => '110.00']]);
});

it('falls back to a single line item from the description', function () {
    Http::fake([PP_INITIATE => Http::response(jsonFixture('wallet/prabhupay/initiate_success.json'))]);

    prabhupay()->initiate(PaymentRequest::make(Money::rupees(50), 'ORDER-PP-2'));

    Http::assertSent(fn (Request $r) => $r['productDetails'][0]['name'] === 'Payment' && $r['productDetails'][0]['amount'] === '50.00');
});

it('uses live endpoints in live mode', function () {
    Http::fake(['https://api.prabhupay.com/api/EPayment/Initiate' => Http::response(jsonFixture('wallet/prabhupay/initiate_success.json'))]);

    prabhupay(['mode' => 'live', 'allow_live' => true])->initiate(ppRequest());

    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.prabhupay.com/api/EPayment/Initiate');
});

it('throws GatewayException on an initiate error', function () {
    Http::fake([PP_INITIATE => Http::response(jsonFixture('wallet/prabhupay/initiate_error.json'))]);

    try {
        prabhupay()->initiate(ppRequest());
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('Invalid credentials')->and($e->providerCode)->toBe('01');
    }
});

it('parses the return callback as an unverified hint', function () {
    $payload = jsonFixture('wallet/prabhupay/callback_success.json');

    $result = prabhupay()->handleCallback($payload);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-PP-1')
        ->and(prabhupay()->referenceFromCallback($payload))->toBe('ORDER-PP-1')
        ->and(prabhupay()->handleCallback(['invoiceNo' => 'X'])->status)->toBe(PaymentStatus::Pending)
        ->and(prabhupay()->handleCallback(['invoiceNo' => 'X', 'status' => 'Cancelled'])->status)->toBe(PaymentStatus::Cancelled);
});

it('verifies with CheckStatus', function () {
    Http::fake([PP_STATUS => Http::response(jsonFixture('wallet/prabhupay/checkstatus_success.json'))]);

    $result = prabhupay()->verify('ORDER-PP-1', Money::rupees(110));

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->toBe('PP-TXN-1')
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->paidAt)->not->toBeNull();

    Http::assertSent(fn (Request $r) => $r->url() === PP_STATUS && $r->method() === 'POST'
        && $r['merchantId'] === 'PPMERCHANT' && $r['password'] === 'pp-secret' && $r['invoiceNo'] === 'ORDER-PP-1');
});

it('maps every native status', function (string $file, PaymentStatus $expected) {
    Http::fake([PP_STATUS => Http::response(jsonFixture("wallet/prabhupay/checkstatus_{$file}.json"))]);

    $result = prabhupay()->verify('ORDER-PP-1', Money::rupees(110));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    ['success', PaymentStatus::Completed],
    ['00', PaymentStatus::Completed],
    ['pending', PaymentStatus::Pending],
    ['failed', PaymentStatus::Failed],
    ['cancelled', PaymentStatus::Cancelled],
    ['not_found', PaymentStatus::NotFound],
]);

it('throws AmountMismatchException when the paid amount differs', function () {
    Http::fake([PP_STATUS => Http::response(jsonFixture('wallet/prabhupay/checkstatus_success.json'))]);

    prabhupay()->verify('ORDER-PP-1', Money::rupees(999));
})->throws(AmountMismatchException::class);

it('throws GatewayException on an API-level CheckStatus error', function () {
    Http::fake([PP_STATUS => Http::response(['status' => '99', 'message' => 'System error', 'data' => null])]);

    prabhupay()->verify('ORDER-PP-1', Money::rupees(110));
})->throws(GatewayException::class, 'System error');
