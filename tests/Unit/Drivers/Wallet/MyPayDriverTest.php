<?php

use Anil\EPay\Drivers\Wallet\MyPayDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Official docs: https://docs.mypay.com.np/merchants
const MYPAY_INITIATE = 'https://stagingapi1.mypay.com.np/api/use-mypay-payments';
const MYPAY_STATUS = 'https://stagingapi1.mypay.com.np/api/use-mypay-payments-status';
const MYPAY_API_KEY = 'urhYBpW+9sl8NjBb/ek3fzy0OqdXAQAlQw4TWUo92v8='; // published sandbox key
const MYPAY_MTID = 'MTI-20261014-0001';

function mypay(array $overrides = []): MyPayDriver
{
    test()->configureDriver('mypay', array_merge([
        'merchant_id' => 'MER-100', 'secret_key' => MYPAY_API_KEY, 'username' => 'merchant-user', 'password' => 'merchant-pass', 'mode' => 'sandbox',
    ], $overrides));

    return app(EPayManager::class)->driver('mypay');
}

function mypayRequest(string $reference = 'ORDER-MYPAY-1'): PaymentRequest
{
    return new PaymentRequest(amount: Money::rupees(100), reference: $reference, description: 'Test order', taxAmount: Money::rupees(10));
}

it('resolves from the manager with the right provider and config', function () {
    expect(mypay())->toBeInstanceOf(MyPayDriver::class)
        ->and(mypay()->name())->toBe(Provider::MyPay)
        ->and(mypay()->requiredConfig())->toBe(['merchant_id', 'secret_key', 'username', 'password']);
});

it('throws ConfigurationException when username or password is missing', function () {
    mypay(['username' => null, 'password' => null]);
})->throws(ConfigurationException::class, 'username, password');

it('initiates with the API_KEY header and the documented JSON body, returning a GET redirect', function () {
    Http::fake([MYPAY_INITIATE => Http::response(jsonFixture('wallet/mypay/initiate_success.json'))]);

    $redirect = mypay()->initiate(mypayRequest());

    expect($redirect->method)->toBe('GET')
        ->and($redirect->url)->toBe('https://stagingapi1.mypay.com.np/payment/MTI-20261014-0001')
        ->and($redirect->reference)->toBe('ORDER-MYPAY-1')
        ->and($redirect->providerReference)->toBe(MYPAY_MTID);

    Http::assertSent(fn (Request $r) => $r->url() === MYPAY_INITIATE
        && $r->method() === 'POST'
        && $r->hasHeader('API_KEY', MYPAY_API_KEY)
        && $r->hasHeader('Content-Type', 'application/json')
        && $r['OrderId'] === 'ORDER-MYPAY-1'
        && $r['Amount'] === '110.00'
        && $r['UserName'] === 'merchant-user'
        && $r['Password'] === 'merchant-pass'
        && $r['MerchantId'] === 'MER-100'
        && $r['ReturnUrl'] === 'https://shop.test/epay/callback/mypay'
        && $r['Remarks'] === 'Test order'
        && ! isset($r['Signature']));
});

it('uses the live endpoint in live mode and honours a per-request return URL', function () {
    Http::fake(['https://smartdigitalnepal.com/api/use-mypay-payments' => Http::response(jsonFixture('wallet/mypay/initiate_success.json'))]);

    mypay(['mode' => 'live'])->initiate(mypayRequest()->with(['successUrl' => 'https://shop.test/ok']));

    Http::assertSent(fn (Request $r) => $r->url() === 'https://smartdigitalnepal.com/api/use-mypay-payments' && $r['ReturnUrl'] === 'https://shop.test/ok');
});

it('rejects an OrderId shorter than 6 characters before calling MyPay', function () {
    Http::fake();

    try {
        mypay()->initiate(mypayRequest('ABC12'));
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->providerCode)->toBe('invalid_reference')->and($e->getMessage())->toContain('at least 6');
    }
    Http::assertNothingSent();
});

it('throws GatewayException with the provider message on the HTTP 400 error envelope', function () {
    Http::fake([MYPAY_INITIATE => Http::response(jsonFixture('wallet/mypay/initiate_error.json'), 400)]);

    try {
        mypay()->initiate(mypayRequest());
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('Invalid Merchant Credentials')
            ->and($e->providerCode)->toBe('3')
            ->and($e->httpStatus)->toBe(400);
    }
});

it('throws GatewayException when a 200 response carries status false or no RedirectURL', function () {
    Http::fake([MYPAY_INITIATE => Http::response(['status' => false, 'ReponseCode' => 3, 'Message' => 'Duplicate OrderId'])]);

    mypay()->initiate(mypayRequest());
})->throws(GatewayException::class, 'Duplicate OrderId');

it('parses the unsigned return URL as a PENDING, unverified hint', function () {
    $payload = jsonFixture('wallet/mypay/callback_return.json');
    $gateway = mypay();

    $result = $gateway->handleCallback($payload);

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-MYPAY-1')
        ->and($result->providerReference)->toBe(MYPAY_MTID)
        ->and($result->amount)->toBeNull()
        ->and($result->meta['gateway_transaction_id'])->toBe('GTI-98765')
        ->and($gateway->referenceFromCallback($payload))->toBe('ORDER-MYPAY-1')
        ->and($gateway->referenceFromCallback([]))->toBeNull()
        ->and($gateway->handleCallback([])->status)->toBe(PaymentStatus::Pending);
});

it('verifies by MerchantTransactionId from context[provider_reference] and flags the amount as unverified', function () {
    Http::fake([MYPAY_STATUS => Http::response(jsonFixture('wallet/mypay/status_success.json'))]);

    $result = mypay()->verify('ORDER-MYPAY-1', Money::rupees(110), ['provider_reference' => MYPAY_MTID]);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->reference)->toBe('ORDER-MYPAY-1')
        ->and($result->providerReference)->toBe(MYPAY_MTID)
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->meta['amount_unverified'])->toBeTrue()
        ->and($result->meta['gateway_transaction_id'])->toBe('GTI-98765')
        ->and($result->paidAt)->not->toBeNull();

    Http::assertSent(fn (Request $r) => $r->url() === MYPAY_STATUS
        && $r->method() === 'POST'
        && $r->hasHeader('API_KEY', MYPAY_API_KEY)
        && $r['MerchantTransactionId'] === MYPAY_MTID
        && ! isset($r['GatewayTransactionId']));
});

it('returns no amount when verify() is called without an expected amount', function () {
    Http::fake([MYPAY_STATUS => Http::response(jsonFixture('wallet/mypay/status_success.json'))]);

    $result = mypay()->status('ORDER-MYPAY-1', ['provider_reference' => MYPAY_MTID]);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->amount)->toBeNull()
        ->and($result->meta)->not->toHaveKey('amount_unverified');
});

it('resolves the MerchantTransactionId from the callback in context', function () {
    Http::fake([MYPAY_STATUS => Http::response(jsonFixture('wallet/mypay/status_success.json'))]);

    mypay()->verify('ORDER-MYPAY-1', null, ['callback' => jsonFixture('wallet/mypay/callback_return.json')]);

    Http::assertSent(fn (Request $r) => $r['MerchantTransactionId'] === MYPAY_MTID && ! isset($r['GatewayTransactionId']));
});

it('falls back to GatewayTransactionId when the callback has no MerchantTransactionId', function () {
    Http::fake([MYPAY_STATUS => Http::response(jsonFixture('wallet/mypay/status_success.json'))]);

    mypay()->verify('ORDER-MYPAY-1', null, ['callback' => ['GatewayTransactionId' => 'GTI-98765', 'TrnxId' => 'ORDER-MYPAY-1']]);

    Http::assertSent(fn (Request $r) => $r['GatewayTransactionId'] === 'GTI-98765' && ! isset($r['MerchantTransactionId']));
});

it('throws GatewayException when no transaction id can be resolved for the status call', function () {
    Http::fake();

    try {
        mypay()->verify('ORDER-MYPAY-1', Money::rupees(110));
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->providerCode)->toBe('missing_provider_reference');
    }
    Http::assertNothingSent();
});

it('maps every documented Status value', function (string $file, PaymentStatus $expected) {
    Http::fake([MYPAY_STATUS => Http::response(jsonFixture("wallet/mypay/status_{$file}.json"))]);

    $result = mypay()->verify('ORDER-MYPAY-1', Money::rupees(110), ['provider_reference' => MYPAY_MTID]);

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
    if ($expected !== PaymentStatus::Completed) {
        expect($result->amount)->toBeNull()
            ->and($result->paidAt)->toBeNull()
            ->and($result->meta)->not->toHaveKey('amount_unverified')
            ->and($result->message)->toContain('MyPay status: ');
    }
})->with([
    ['success', PaymentStatus::Completed],
    ['failed', PaymentStatus::Failed],
    ['cancelled', PaymentStatus::Cancelled],
    ['pending', PaymentStatus::Pending],
    ['incomplete', PaymentStatus::Pending],
    ['unknown', PaymentStatus::Ambiguous],
]);

it('returns NOT_FOUND on the HTTP 400 "Order Not Found" envelope', function () {
    Http::fake([MYPAY_STATUS => Http::response(jsonFixture('wallet/mypay/status_not_found.json'), 400)]);

    $result = mypay()->verify('ORDER-MYPAY-1', Money::rupees(110), ['provider_reference' => MYPAY_MTID]);

    expect($result->status)->toBe(PaymentStatus::NotFound)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->toBe(MYPAY_MTID)
        ->and($result->message)->toBe('Order Not Found');
});

it('throws GatewayException on other status-API errors and on non-JSON responses', function () {
    Http::fake([MYPAY_STATUS => Http::sequence()
        ->push(['status' => false, 'ReponseCode' => 3, 'Message' => 'Invalid API Key'], 400)
        ->push('<html>oops</html>', 502)]);

    try {
        mypay()->verify('ORDER-MYPAY-1', null, ['provider_reference' => MYPAY_MTID]);
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('Invalid API Key')->and($e->providerCode)->toBe('3');
    }

    expect(fn () => mypay()->verify('ORDER-MYPAY-1', null, ['provider_reference' => MYPAY_MTID]))->toThrow(GatewayException::class);
});

it('carries the MerchantTransactionId from initiate through the manager into verify', function () {
    Http::fake([
        MYPAY_INITIATE => Http::response(jsonFixture('wallet/mypay/initiate_success.json')),
        MYPAY_STATUS => Http::response(jsonFixture('wallet/mypay/status_success.json')),
    ]);
    mypay();
    $manager = app(EPayManager::class);

    $redirect = $manager->checkout(mypayRequest('ORDER-MYPAY-FLOW'), 'mypay');
    expect($redirect->providerReference)->toBe(MYPAY_MTID);

    $result = $manager->confirm('ORDER-MYPAY-FLOW', 'mypay');

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->amount->paisa)->toBe(11000)
        ->and($result->meta['amount_unverified'])->toBeTrue();
    Http::assertSent(fn (Request $r) => $r->url() === MYPAY_STATUS && $r['MerchantTransactionId'] === MYPAY_MTID);
});
