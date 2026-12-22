<?php

use Anil\EPay\Drivers\Wallet\KhaltiDriver;
use Anil\EPay\DTO\Customer;
use Anil\EPay\DTO\LineItem;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const KHALTI_INITIATE = 'https://dev.khalti.com/api/v2/epayment/initiate/';
const KHALTI_LOOKUP = 'https://dev.khalti.com/api/v2/epayment/lookup/';
const KHALTI_PIDX = 'bZQLD9wRVWo4CdESSfuSsB';
const KHALTI_TXN = '4H7AhoXDJWg5WjrcPT9ixW';
const KHALTI_REFUND = 'https://dev.khalti.com/api/merchant-transaction/'.KHALTI_TXN.'/refund/';

function khalti(array $overrides = []): KhaltiDriver
{
    test()->configureDriver('khalti', array_merge(['secret_key' => 'live_secret_key_test', 'website_url' => 'https://shop.test', 'mode' => 'sandbox'], $overrides));

    return app(EPayManager::class)->driver('khalti');
}

function khaltiRequest(): PaymentRequest
{
    return new PaymentRequest(
        amount: Money::rupees(1000),
        reference: 'ORDER-KH-1',
        description: 'Test order',
        customer: new Customer('Ram', 'ram@example.test', '9800000000'),
        taxAmount: Money::rupees(100),
        items: [new LineItem('SKU-1', 'Widget', Money::rupees(500), 2)],
        meta: ['merchant_note' => 'hello', 'ignored' => 'x'],
    );
}

it('resolves from the manager with the right provider', function () {
    expect(khalti())->toBeInstanceOf(KhaltiDriver::class)
        ->and(khalti()->name())->toBe(Provider::Khalti)
        ->and(khalti()->requiredConfig())->toBe(['secret_key'])
        ->and(khalti()->supports(Capability::Refund))->toBeTrue()
        ->and(khalti()->supports(Capability::PartialRefund))->toBeTrue();
});

it('throws ConfigurationException when the secret key is missing', function () {
    khalti(['secret_key' => '']);
})->throws(ConfigurationException::class, 'secret_key');

it('initiates with Key auth, paisa amount and returns a GET redirect carrying pidx', function () {
    Http::fake([KHALTI_INITIATE => Http::response(jsonFixture('wallet/khalti/initiate_success.json'))]);

    $redirect = khalti()->initiate(khaltiRequest());

    expect($redirect->method)->toBe('GET')
        ->and($redirect->url)->toBe('https://test-pay.khalti.com/?pidx='.KHALTI_PIDX)
        ->and($redirect->reference)->toBe('ORDER-KH-1')
        ->and($redirect->providerReference)->toBe(KHALTI_PIDX)
        ->and($redirect->expiresAt?->toIso8601String())->toBe('2026-10-14T10:30:00+05:45')
        ->and($redirect->meta['expires_in'])->toBe(1800);

    Http::assertSent(fn (Request $r) => $r->url() === KHALTI_INITIATE
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Key live_secret_key_test')
        && $r['amount'] === 110000
        && $r['purchase_order_id'] === 'ORDER-KH-1'
        && $r['purchase_order_name'] === 'Test order'
        && $r['return_url'] === 'https://shop.test/epay/callback/khalti'
        && $r['website_url'] === 'https://shop.test'
        && $r['customer_info'] === ['name' => 'Ram', 'email' => 'ram@example.test', 'phone' => '9800000000']
        && $r['amount_breakdown'] === [['label' => 'Amount', 'amount' => 100000], ['label' => 'Tax', 'amount' => 10000]]
        && $r['product_details'][0]['identity'] === 'SKU-1'
        && $r['product_details'][0]['total_price'] === 100000
        && $r['merchant_note'] === 'hello'
        && ! isset($r['ignored']));
});

it('uses the live endpoints in live mode', function () {
    Http::fake(['https://khalti.com/api/v2/epayment/initiate/' => Http::response(jsonFixture('wallet/khalti/initiate_success.json'))]);

    khalti(['mode' => 'live'])->initiate(khaltiRequest());

    Http::assertSent(fn (Request $r) => $r->url() === 'https://khalti.com/api/v2/epayment/initiate/');
});

it('rejects amounts below 1000 paisa before calling Khalti', function () {
    Http::fake();

    try {
        khalti()->initiate(PaymentRequest::make(Money::paisa(999), 'ORDER-KH-SMALL'));
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->providerCode)->toBe('amount_too_small');
    }
    Http::assertNothingSent();
});

it('throws GatewayException with the provider error on a failed initiate', function () {
    Http::fake([KHALTI_INITIATE => Http::response(jsonFixture('wallet/khalti/initiate_error.json'), 400)]);

    try {
        khalti()->initiate(khaltiRequest());
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('Enter a valid URL')
            ->and($e->providerCode)->toBe('validation_error')
            ->and($e->httpStatus)->toBe(400);
    }
});

it('treats the return callback as an unverified hint', function () {
    $payload = jsonFixture('wallet/khalti/callback_success.json');

    $result = khalti()->handleCallback($payload);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-KH-1')
        ->and($result->providerReference)->toBe(KHALTI_PIDX)
        ->and($result->amount->paisa)->toBe(110000)
        ->and($result->meta['transaction_id'])->toBe('4H7AhoXDJWg5WjrcPT9ixW')
        ->and(khalti()->referenceFromCallback($payload))->toBe('ORDER-KH-1')
        ->and(khalti()->referenceFromCallback([]))->toBeNull();
});

it('maps callback statuses', function (string $native, PaymentStatus $expected) {
    expect(khalti()->handleCallback(['purchase_order_id' => 'X', 'status' => $native])->status)->toBe($expected);
})->with([
    ['Completed', PaymentStatus::Completed],
    ['Pending', PaymentStatus::Pending],
    ['User canceled', PaymentStatus::Cancelled],
    ['Expired', PaymentStatus::Expired],
    ['Something else', PaymentStatus::Ambiguous],
]);

it('verifies by pidx from context[provider_reference] with amount in paisa and fee', function () {
    Http::fake([KHALTI_LOOKUP => Http::response(jsonFixture('wallet/khalti/lookup_completed.json'))]);

    $result = khalti()->verify('ORDER-KH-1', Money::paisa(110000), ['provider_reference' => KHALTI_PIDX]);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->reference)->toBe('ORDER-KH-1')
        ->and($result->providerReference)->toBe(KHALTI_PIDX)
        ->and($result->amount->paisa)->toBe(110000)
        ->and($result->fee->paisa)->toBe(3300)
        ->and($result->meta['transaction_id'])->toBe('4H7AhoXDJWg5WjrcPT9ixW')
        ->and($result->paidAt)->not->toBeNull();

    Http::assertSent(fn (Request $r) => $r->url() === KHALTI_LOOKUP
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Key live_secret_key_test')
        && $r['pidx'] === KHALTI_PIDX);
});

it('falls back to the pidx from the callback context', function () {
    Http::fake([KHALTI_LOOKUP => Http::response(jsonFixture('wallet/khalti/lookup_completed.json'))]);

    khalti()->verify('ORDER-KH-1', null, ['callback' => jsonFixture('wallet/khalti/callback_success.json')]);

    Http::assertSent(fn (Request $r) => $r['pidx'] === KHALTI_PIDX);
});

it('throws GatewayException when no pidx is available', function () {
    Http::fake();

    khalti()->verify('ORDER-KH-1', Money::paisa(110000));
})->throws(GatewayException::class, 'pidx');

it('maps every lookup status, honouring the documented HTTP code per status', function (string $file, int $http, PaymentStatus $expected) {
    // docs.khalti.com/khalti-epayment/ "Payment Status Code": Expired and User canceled are answered with HTTP 400.
    Http::fake([KHALTI_LOOKUP => Http::response(jsonFixture("wallet/khalti/lookup_{$file}.json"), $http)]);

    $result = khalti()->verify('ORDER-KH-1', Money::paisa(110000), ['provider_reference' => KHALTI_PIDX]);

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    ['completed', 200, PaymentStatus::Completed],
    ['pending', 200, PaymentStatus::Pending],
    ['initiated', 200, PaymentStatus::Initiated],
    ['refunded', 200, PaymentStatus::Refunded],
    ['partially_refunded', 200, PaymentStatus::PartiallyRefunded],
    ['expired', 400, PaymentStatus::Expired],
    ['user_canceled', 400, PaymentStatus::Cancelled],
]);

it('returns NOT_FOUND for an unknown pidx whatever the HTTP code', function (int $http) {
    // Documented body {"detail": "Not found.", "error_key": "validation_error"}; the HTTP code is not documented.
    Http::fake([KHALTI_LOOKUP => Http::response(jsonFixture('wallet/khalti/lookup_not_found.json'), $http)]);

    $result = khalti()->verify('ORDER-KH-1', Money::paisa(110000), ['provider_reference' => 'nope']);

    expect($result->status)->toBe(PaymentStatus::NotFound)->and($result->verified)->toBeTrue();
})->with([404, 400]);

it('throws GatewayException on an invalid key (HTTP 401)', function () {
    Http::fake([KHALTI_LOOKUP => Http::response(['detail' => 'Invalid token.', 'status_code' => 401], 401)]);

    khalti()->verify('ORDER-KH-1', null, ['provider_reference' => KHALTI_PIDX]);
})->throws(GatewayException::class, 'Invalid token');

it('refunds in full using the transaction_id from meta', function () {
    Http::fake([KHALTI_REFUND => Http::response(jsonFixture('wallet/khalti/refund_success.json'))]);

    $result = khalti()->refund(new RefundRequest('ORDER-KH-1', KHALTI_PIDX, meta: ['transaction_id' => KHALTI_TXN]));

    expect($result->success)->toBeTrue()
        ->and($result->provider)->toBe(Provider::Khalti)
        ->and($result->reference)->toBe('ORDER-KH-1')
        ->and($result->refundReference)->toBe(KHALTI_TXN)
        ->and($result->amount)->toBeNull()
        ->and($result->message)->toBe('Transaction refund successful.');

    Http::assertSent(fn (Request $r) => $r->url() === KHALTI_REFUND
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Key live_secret_key_test')
        && $r->data() === []);
});

it('refunds partially (paisa) and adds mobile for bank refunds', function () {
    Http::fake([KHALTI_REFUND => Http::response(jsonFixture('wallet/khalti/refund_success.json'))]);

    $result = khalti()->refund(new RefundRequest('ORDER-KH-1', KHALTI_PIDX, Money::rupees(50), meta: ['transaction_id' => KHALTI_TXN, 'mobile' => '9800000001']));

    expect($result->success)->toBeTrue()->and($result->amount->paisa)->toBe(5000);
    Http::assertSent(fn (Request $r) => $r->url() === KHALTI_REFUND && $r['amount'] === 5000 && $r['mobile'] === '9800000001');
});

it('looks the transaction_id up by pidx when meta does not carry it', function () {
    Http::fake([
        KHALTI_LOOKUP => Http::response(jsonFixture('wallet/khalti/lookup_completed.json')),
        KHALTI_REFUND => Http::response(jsonFixture('wallet/khalti/refund_success.json')),
    ]);

    $result = khalti()->refund(new RefundRequest('ORDER-KH-1', KHALTI_PIDX));

    expect($result->success)->toBeTrue()->and($result->refundReference)->toBe(KHALTI_TXN);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => $r->url() === KHALTI_LOOKUP && $r['pidx'] === KHALTI_PIDX);
});

it('throws GatewayException when a refund has neither transaction_id nor pidx', function () {
    Http::fake();

    khalti()->refund(new RefundRequest('ORDER-KH-1'));
})->throws(GatewayException::class, 'transaction_id');

it('throws GatewayException when Khalti rejects the refund', function () {
    Http::fake([KHALTI_REFUND => Http::response(['detail' => 'Transaction already refunded.'], 400)]);

    khalti()->refund(new RefundRequest('ORDER-KH-1', KHALTI_PIDX, meta: ['transaction_id' => KHALTI_TXN]));
})->throws(GatewayException::class, 'already refunded');

it('throws AmountMismatchException when the paid amount differs', function () {
    Http::fake([KHALTI_LOOKUP => Http::response(jsonFixture('wallet/khalti/lookup_completed.json'))]);

    khalti()->verify('ORDER-KH-1', Money::paisa(100000), ['provider_reference' => KHALTI_PIDX]);
})->throws(AmountMismatchException::class);

it('does not assert the amount for non-completed statuses', function () {
    Http::fake([KHALTI_LOOKUP => Http::response(jsonFixture('wallet/khalti/lookup_pending.json'))]);

    expect(khalti()->verify('ORDER-KH-1', Money::paisa(1), ['provider_reference' => KHALTI_PIDX])->status)->toBe(PaymentStatus::Pending);
});

it('throws GatewayException on a non-JSON lookup response', function () {
    Http::fake([KHALTI_LOOKUP => Http::response('Bad gateway', 502)]);

    khalti()->verify('ORDER-KH-1', null, ['provider_reference' => KHALTI_PIDX]);
})->throws(GatewayException::class);
