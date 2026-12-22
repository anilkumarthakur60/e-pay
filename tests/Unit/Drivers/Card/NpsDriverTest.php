<?php

use Anil\EPay\Drivers\Card\NpsDriver;
use Anil\EPay\DTO\Instrument;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Illuminate\Support\Facades\Http;

const NPS_SECRET = 'nps-secret';

function nps(array $extra = []): NpsDriver
{
    test()->configureDriver('nps', array_merge([
        'merchant_id' => '7001',
        'merchant_name' => 'TestShop',
        'api_username' => 'apiuser',
        'api_password' => 'apipass',
        'secret_key' => NPS_SECRET,
    ], $extra));

    return app(EPayManager::class)->driver('nps');
}

/** Reference implementation of the NPS signature: values of ksort-ed fields, concatenated, HMAC-SHA512 hex. */
function npsSign(array $fields, string $secret = NPS_SECRET): string
{
    unset($fields['Signature']);
    ksort($fields, SORT_STRING);

    return hash_hmac('sha512', implode('', $fields), $secret);
}

/** Expose the protected sign() for the ordering test. */
function npsDriverSign(NpsDriver $driver, array $fields): string
{
    return (fn () => $this->sign($fields))->call($driver);
}

function npsStatus(string $status): array
{
    $fx = jsonFixture('card/nps/check_status_success.json');
    $fx['data']['Status'] = $status;

    return $fx;
}

// ------------------------------------------------------------------ signature

it('signs the concatenated values of all fields sorted by key name', function () {
    $driver = nps();

    // Deliberately unsorted input; the signature must not depend on the input order.
    $fields = [
        'MerchantTxnId' => 'ORDER-1',
        'Amount' => '100.00',
        'MerchantName' => 'TestShop',
        'ProcessId' => 'PRC-1',
        'MerchantId' => '7001',
        'Signature' => 'ignored',
    ];

    // Sorted by key: Amount, MerchantId, MerchantName, MerchantTxnId, ProcessId
    $canonical = '100.00'.'7001'.'TestShop'.'ORDER-1'.'PRC-1';
    $expected = hash_hmac('sha512', $canonical, NPS_SECRET);

    expect(npsDriverSign($driver, $fields))->toBe($expected)
        ->and(npsDriverSign($driver, array_reverse($fields, true)))->toBe($expected)
        ->and(npsDriverSign($driver, ['MerchantId' => '7001', 'Amount' => '100.00']))
        ->not->toBe(hash_hmac('sha512', '7001'.'100.00', NPS_SECRET))
        ->and(npsDriverSign($driver, ['MerchantId' => '7001', 'Amount' => '100.00']))
        ->toBe(hash_hmac('sha512', '100.00'.'7001', NPS_SECRET))
        ->and(strlen($expected))->toBe(128);
});

// ------------------------------------------------------------------ config

it('requires merchant and api credentials', function () {
    expect(nps()->requiredConfig())->toBe(['merchant_id', 'merchant_name', 'api_username', 'api_password', 'secret_key'])
        ->and(nps()->name())->toBe(Provider::Nps)
        ->and(nps()->supports(Capability::Instruments))->toBeTrue()
        ->and(nps()->supports(Capability::Refund))->toBeFalse();
});

it('throws ConfigurationException when api credentials are missing', function () {
    nps(['api_password' => null, 'secret_key' => '']);
})->throws(ConfigurationException::class, 'api_password, secret_key');

// ------------------------------------------------------------------ initiate

it('fetches a ProcessId then builds a signed POST to the gateway', function () {
    Http::fake(['apisandbox.nepalpayment.com/GetProcessId' => Http::response(jsonFixture('card/nps/get_process_id.json'))]);

    $redirect = nps()->initiate(new PaymentRequest(
        amount: Money::rupees(100),
        reference: 'ORDER-1',
        description: 'Test order',
        meta: ['instrument_code' => 'NICAB'],
    ));

    Http::assertSent(function ($request) {
        $body = $request->data();

        return $request->url() === 'https://apisandbox.nepalpayment.com/GetProcessId'
            && $request->method() === 'POST'
            && $request->isJson()
            && $request->header('Authorization')[0] === 'Basic '.base64_encode('apiuser:apipass')
            && $body['MerchantId'] === '7001'
            && $body['MerchantName'] === 'TestShop'
            && $body['Amount'] === '100.00'
            && $body['MerchantTxnId'] === 'ORDER-1'
            && $body['Signature'] === npsSign($body);
    });

    $f = $redirect->fields;
    expect($redirect->method)->toBe('POST')
        ->and($redirect->url)->toBe('https://gatewaysandbox.nepalpayment.com/Payment/Index')
        ->and($redirect->reference)->toBe('ORDER-1')
        ->and($redirect->providerReference)->toBe('PRC-20260101-0001')
        ->and($redirect->meta)->toBe(['process_id' => 'PRC-20260101-0001', 'instrument_code' => 'NICAB'])
        ->and($f['MerchantId'])->toBe('7001')
        ->and($f['MerchantName'])->toBe('TestShop')
        ->and($f['Amount'])->toBe('100.00')
        ->and($f['MerchantTxnId'])->toBe('ORDER-1')
        ->and($f['ProcessId'])->toBe('PRC-20260101-0001')
        ->and($f['TransactionRemarks'])->toBe('Test order')
        ->and($f['InstrumentCode'])->toBe('NICAB')
        ->and($f['ResponseUrl'])->toBe('https://shop.test/epay/callback/nps')
        ->and($f['Signature'])->toBe(npsSign($f));
});

it('omits InstrumentCode when not requested', function () {
    Http::fake(['apisandbox.nepalpayment.com/*' => Http::response(jsonFixture('card/nps/get_process_id.json'))]);
    $f = nps()->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-2'))->fields;

    expect($f)->not->toHaveKey('InstrumentCode')
        ->and($f['Signature'])->toBe(npsSign($f));
});

it('throws GatewayException when GetProcessId returns an error code', function () {
    Http::fake(['apisandbox.nepalpayment.com/*' => Http::response(jsonFixture('card/nps/get_process_id_error.json'))]);
    nps()->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-3'));
})->throws(GatewayException::class, 'Invalid signature');

it('throws GatewayException on HTTP failure', function () {
    Http::fake(['apisandbox.nepalpayment.com/*' => Http::response(['message' => 'Unauthorized'], 401)]);
    nps()->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-3'));
})->throws(GatewayException::class, 'Unauthorized');

it('uses live endpoints in live mode', function () {
    Http::fake(['api.nepalpayment.com/*' => Http::response(jsonFixture('card/nps/get_process_id.json'))]);
    $redirect = nps(['mode' => 'live'])->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-4'));

    expect($redirect->url)->toBe('https://gateway.nepalpayment.com/Payment/Index');
    Http::assertSent(fn ($r) => $r->url() === 'https://api.nepalpayment.com/GetProcessId');
});

// ------------------------------------------------------------------ callback

it('treats the unsigned return GET as a pending, unverified result', function () {
    $d = nps();
    $result = $d->handleCallback(['MerchantTxnId' => 'ORDER-1', 'GatewayTxnId' => 'NPS-TXN-98765']);

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-1')
        ->and($result->providerReference)->toBe('NPS-TXN-98765')
        ->and($d->referenceFromCallback(['MerchantTxnId' => 'X']))->toBe('X')
        ->and($d->referenceFromCallback([]))->toBeNull();
});

// ------------------------------------------------------------------ verify

it('verifies through CheckTransactionStatus', function () {
    Http::fake(['apisandbox.nepalpayment.com/CheckTransactionStatus' => Http::response(jsonFixture('card/nps/check_status_success.json'))]);

    $result = nps()->verify('ORDER-1', Money::rupees(100));

    Http::assertSent(function ($request) {
        $body = $request->data();

        return $request->url() === 'https://apisandbox.nepalpayment.com/CheckTransactionStatus'
            && $request->header('Authorization')[0] === 'Basic '.base64_encode('apiuser:apipass')
            && $body === ['MerchantId' => '7001', 'MerchantName' => 'TestShop', 'MerchantTxnId' => 'ORDER-1', 'Signature' => npsSign($body)];
    });

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->provider)->toBe(Provider::Nps)
        ->and($result->reference)->toBe('ORDER-1')
        ->and($result->providerReference)->toBe('NPS-TXN-98765')
        ->and($result->amount->paisa)->toBe(10000)
        ->and($result->fee->paisa)->toBe(250)
        ->and($result->paidAt?->format('Y-m-d H:i:s'))->toBe('2026-01-01 12:03:21')
        ->and($result->meta['instrument'])->toBe('Visa Card')
        ->and($result->meta['native_status'])->toBe('Success');
});

it('maps every NPS status', function (string $native, PaymentStatus $expected) {
    Http::fake(['apisandbox.nepalpayment.com/*' => Http::response(npsStatus($native))]);
    $result = nps()->verify('ORDER-1');

    expect($result->status)->toBe($expected)
        ->and($result->verified)->toBeTrue()
        ->and($result->paidAt)->toBe($expected === PaymentStatus::Completed ? $result->paidAt : null);
})->with([
    'Success' => ['Success', PaymentStatus::Completed],
    'Pending' => ['Pending', PaymentStatus::Pending],
    'Fail' => ['Fail', PaymentStatus::Failed],
    'Cancel' => ['Cancel', PaymentStatus::Cancelled],
    'lowercase' => ['success', PaymentStatus::Completed],
    'unknown' => ['Weird', PaymentStatus::Ambiguous],
]);

it('throws AmountMismatchException when the paid amount differs', function () {
    Http::fake(['apisandbox.nepalpayment.com/*' => Http::response(jsonFixture('card/nps/check_status_success.json'))]);
    nps()->verify('ORDER-1', Money::rupees(250));
})->throws(AmountMismatchException::class);

it('does not assert the amount for non-completed statuses', function () {
    Http::fake(['apisandbox.nepalpayment.com/*' => Http::response(npsStatus('Fail'))]);
    expect(nps()->verify('ORDER-1', Money::rupees(250))->status)->toBe(PaymentStatus::Failed);
});

// ------------------------------------------------------------------ instruments / service charge

it('lists payment instruments', function () {
    Http::fake(['apisandbox.nepalpayment.com/GetPaymentInstrumentDetails' => Http::response(jsonFixture('card/nps/instruments.json'))]);

    $list = nps()->instruments();

    Http::assertSent(fn ($r) => $r->url() === 'https://apisandbox.nepalpayment.com/GetPaymentInstrumentDetails'
        && $r->data()['Signature'] === npsSign($r->data()));

    expect($list)->toHaveCount(3)
        ->and($list[0])->toBeInstanceOf(Instrument::class)
        ->and($list[0]->code)->toBe('NICAB')
        ->and($list[0]->name)->toBe('NIC Asia Bank')
        ->and($list[0]->type)->toBe('EBanking')
        ->and($list[0]->logoUrl)->toBe('https://static.nepalpayment.com/logos/nicab.png')
        ->and($list[1]->type)->toBe('Wallet')
        ->and($list[2]->code)->toBe('VISA')
        ->and($list[2]->logoUrl)->toBeNull()
        ->and($list[2]->raw['InstitutionName'])->toBe('Nabil Bank');
});

it('fetches the service charge for an amount and instrument', function () {
    Http::fake(['apisandbox.nepalpayment.com/GetServiceCharge' => Http::response(jsonFixture('card/nps/service_charge.json'))]);

    $fee = nps()->serviceCharge(Money::rupees(100), 'VISA');

    Http::assertSent(fn ($r) => $r->url() === 'https://apisandbox.nepalpayment.com/GetServiceCharge'
        && $r->data()['Amount'] === '100.00'
        && $r->data()['InstrumentCode'] === 'VISA'
        && $r->data()['Signature'] === npsSign($r->data()));

    expect($fee->paisa)->toBe(250);
});

it('derives the service charge from TotalAmount when no explicit charge is returned', function () {
    Http::fake(['apisandbox.nepalpayment.com/*' => Http::response(['code' => '0', 'data' => ['Amount' => '100.00', 'TotalAmount' => '103.00']])]);
    expect(nps()->serviceCharge(Money::rupees(100))->paisa)->toBe(300);
    Http::assertSent(fn ($r) => ! array_key_exists('InstrumentCode', $r->data()));
});
