<?php

use Anil\EPay\Drivers\Wallet\ImePayDriver;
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

const IME_TOKEN = 'https://stg.imepay.com.np:7979/api/Web/GetToken';
const IME_CONFIRM = 'https://stg.imepay.com.np:7979/api/Web/Confirm';
const IME_RECHECK = 'https://stg.imepay.com.np:7979/api/Web/Recheck';
const IME_CHECKOUT = 'https://stg.imepay.com.np:7979/WebCheckout/Checkout';

function imepay(array $overrides = []): ImePayDriver
{
    test()->configureDriver('imepay', array_merge([
        'merchant_code' => 'TESTMERCHANT', 'module' => 'TESTMODULE', 'username' => 'user', 'password' => 'pass', 'mode' => 'sandbox', 'response_method' => 'POST',
    ], $overrides));

    return app(EPayManager::class)->driver('imepay');
}

function imeRequest(): PaymentRequest
{
    return new PaymentRequest(amount: Money::rupees(100), reference: 'ORDER-IME-1', taxAmount: Money::rupees(10));
}

function imeAuth(Request $r): bool
{
    // Official IME Pay WooCommerce/WHMCS plugins send Module base64-encoded.
    return $r->hasHeader('Authorization', 'Basic '.base64_encode('user:pass')) && $r->hasHeader('Module', base64_encode('TESTMODULE'));
}

it('resolves from the manager with the right provider', function () {
    expect(imepay())->toBeInstanceOf(ImePayDriver::class)
        ->and(imepay()->name())->toBe(Provider::ImePay)
        ->and(imepay()->requiredConfig())->toBe(['merchant_code', 'module', 'username', 'password']);
});

it('throws ConfigurationException when credentials are missing', function () {
    imepay(['username' => null, 'password' => null]);
})->throws(ConfigurationException::class, 'username, password');

it('gets a token then redirects to Checkout?data=<base64> as the official plugin does', function () {
    Http::fake([IME_TOKEN => Http::response(jsonFixture('wallet/imepay/gettoken_success.json'))]);

    $redirect = imepay()->initiate(imeRequest());

    expect($redirect->method)->toBe('GET')
        ->and($redirect->url)->toBe(IME_CHECKOUT)
        ->and($redirect->reference)->toBe('ORDER-IME-1')
        ->and($redirect->providerReference)->toBe('TKN-123456')
        ->and(base64_decode($redirect->fields['data']))->toBe('TKN-123456|TESTMERCHANT|ORDER-IME-1|110.00|POST|https://shop.test/epay/callback/imepay|https://shop.test/epay/cancel/imepay')
        ->and($redirect->fullUrl())->toStartWith(IME_CHECKOUT.'?data=');

    Http::assertSent(fn (Request $r) => $r->url() === IME_TOKEN && $r->method() === 'POST' && imeAuth($r)
        && $r['MerchantCode'] === 'TESTMERCHANT' && $r['Amount'] === '110.00' && $r['RefId'] === 'ORDER-IME-1');
});

it('uses live endpoints and the GET response method when configured', function () {
    Http::fake(['https://payment.imepay.com.np:7979/api/Web/GetToken' => Http::response(jsonFixture('wallet/imepay/gettoken_success.json'))]);

    $redirect = imepay(['mode' => 'live', 'response_method' => 'GET'])->initiate(imeRequest());

    expect($redirect->url)->toBe('https://payment.imepay.com.np:7979/WebCheckout/Checkout')
        ->and(base64_decode($redirect->fields['data']))->toContain('|110.00|GET|');
});

it('throws GatewayException when GetToken fails', function () {
    Http::fake([IME_TOKEN => Http::response(jsonFixture('wallet/imepay/gettoken_error.json'))]);

    try {
        imepay()->initiate(imeRequest());
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('Invalid merchant')->and($e->providerCode)->toBe('1');
    }
});

it('extracts the reference from the base64 callback', function () {
    expect(imepay()->referenceFromCallback(jsonFixture('wallet/imepay/callback_success.json')))->toBe('ORDER-IME-1')
        ->and(imepay()->referenceFromCallback(['data' => 'not-base64!!']))->toBeNull()
        ->and(imepay()->referenceFromCallback([]))->toBeNull();
});

it('confirms a successful callback before returning an unverified result', function () {
    Http::fake([IME_CONFIRM => Http::response(jsonFixture('wallet/imepay/confirm_success.json'))]);

    $result = imepay()->handleCallback(jsonFixture('wallet/imepay/callback_success.json'));

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-IME-1')
        ->and($result->providerReference)->toBe('TKN-123456')
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->meta['transaction_id'])->toBe('IME-TXN-1')
        ->and($result->raw['confirm']['ResponseCode'])->toBe(0);

    Http::assertSent(fn (Request $r) => $r->url() === IME_CONFIRM && imeAuth($r)
        && $r['TokenId'] === 'TKN-123456' && $r['MerchantCode'] === 'TESTMERCHANT' && $r['RefId'] === 'ORDER-IME-1' && $r['TransactionId'] === 'IME-TXN-1' && $r['Msisdn'] === '9801234567');
});

it('parses the flat-field POST callback used by the official plugins and skips Confirm without a TokenId', function () {
    Http::fake();
    $payload = jsonFixture('wallet/imepay/callback_post_fields.json');

    $result = imepay()->handleCallback($payload);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-IME-1')
        ->and($result->providerReference)->toBeNull()
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->meta['transaction_id'])->toBe('IME-TXN-1')
        ->and(imepay()->referenceFromCallback($payload))->toBe('ORDER-IME-1');
    Http::assertNothingSent();
});

it('confirms a flat-field callback when it carries the TokenId', function () {
    Http::fake([IME_CONFIRM => Http::response(jsonFixture('wallet/imepay/confirm_success.json'))]);

    $result = imepay()->handleCallback(jsonFixture('wallet/imepay/callback_post_fields.json') + ['TokenId' => 'TKN-123456']);

    expect($result->providerReference)->toBe('TKN-123456')->and($result->raw['confirm']['ResponseCode'])->toBe(0);
    Http::assertSent(fn (Request $r) => $r->url() === IME_CONFIRM && $r['TokenId'] === 'TKN-123456');
});

it('throws GatewayException when Confirm is rejected', function () {
    Http::fake([IME_CONFIRM => Http::response(['ResponseCode' => 1, 'ResponseDescription' => 'Token expired'])]);

    imepay()->handleCallback(jsonFixture('wallet/imepay/callback_success.json'));
})->throws(GatewayException::class, 'Token expired');

it('does not call Confirm for failed or cancelled callbacks', function (string $file, PaymentStatus $expected) {
    Http::fake();

    $result = imepay()->handleCallback(jsonFixture("wallet/imepay/callback_{$file}.json"));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeFalse();
    Http::assertNothingSent();
})->with([
    ['failed', PaymentStatus::Failed],
    ['cancelled', PaymentStatus::Cancelled],
]);

it('returns CANCELLED when the cancel URL is hit without data', function () {
    expect(imepay()->handleCallback([])->status)->toBe(PaymentStatus::Cancelled);
});

it('verifies via Recheck using the token from context', function () {
    Http::fake([IME_RECHECK => Http::response(jsonFixture('wallet/imepay/recheck_success.json'))]);

    $result = imepay()->verify('ORDER-IME-1', Money::rupees(110), ['provider_reference' => 'TKN-123456']);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->toBe('TKN-123456')
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->meta['transaction_id'])->toBe('IME-TXN-1');

    Http::assertSent(fn (Request $r) => $r->url() === IME_RECHECK && imeAuth($r)
        && $r['MerchantCode'] === 'TESTMERCHANT' && $r['RefId'] === 'ORDER-IME-1' && $r['TokenId'] === 'TKN-123456');
});

it('takes the token from the callback context when no provider reference is given', function () {
    Http::fake([IME_RECHECK => Http::response(jsonFixture('wallet/imepay/recheck_success.json'))]);

    imepay()->verify('ORDER-IME-1', Money::rupees(110), ['callback' => jsonFixture('wallet/imepay/callback_success.json')]);

    Http::assertSent(fn (Request $r) => $r['TokenId'] === 'TKN-123456');
});

it('throws GatewayException when no token is available', function () {
    Http::fake();

    imepay()->verify('ORDER-IME-1');
})->throws(GatewayException::class, 'TokenId');

it('maps every Recheck response code', function (string $file, PaymentStatus $expected) {
    Http::fake([IME_RECHECK => Http::response(jsonFixture("wallet/imepay/recheck_{$file}.json"))]);

    $result = imepay()->verify('ORDER-IME-1', Money::rupees(110), ['provider_reference' => 'TKN-123456']);

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    ['success', PaymentStatus::Completed],
    ['failed', PaymentStatus::Failed],
    ['cancelled', PaymentStatus::Cancelled],
    ['invalid', PaymentStatus::Failed],
    ['unknown', PaymentStatus::Ambiguous],
]);

it('throws AmountMismatchException when the paid amount differs', function () {
    Http::fake([IME_RECHECK => Http::response(jsonFixture('wallet/imepay/recheck_success.json'))]);

    imepay()->verify('ORDER-IME-1', Money::rupees(999), ['provider_reference' => 'TKN-123456']);
})->throws(AmountMismatchException::class);
