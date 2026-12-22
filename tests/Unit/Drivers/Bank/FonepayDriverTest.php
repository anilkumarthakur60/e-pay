<?php

use Anil\EPay\Drivers\Bank\FonepayDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\QrPayload;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

const FONEPAY_SECRET = 'fonepay';

const FONEPAY_REQUEST = 'https://dev-clientapi.fonepay.com/api/merchantRequest';

const FONEPAY_VERIFY = 'https://dev-clientapi.fonepay.com/api/merchantRequest/verificationMerchant';

const FONEPAY_QR = 'https://uat-new-merchant-api.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrDownload';

const FONEPAY_QR_STATUS = 'https://uat-new-merchant-api.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrGetStatus';

function xmlFixture(string $path): string
{
    return (string) file_get_contents(__DIR__.'/../../../Fixtures/'.$path);
}

/**
 * hex(HMAC-SHA512("NBQM,P,TEST-1,100.00,NPR,01/02/2025,r1,r2,https://shop.test/epay/callback/fonepay", "fonepay")).
 * Hard-coded on purpose: a change in field order or formatting must show up as a diff here.
 */
const FONEPAY_EXPECTED_DV = 'c5e5e5bf316dfaaabe9448c369c059f03092c8be633571caab7f68f2759f2d177425416fef0fa4171f520f7cad6038a0a2e7f1a754b4759066405897571bd34b';

function fonepay(array $overrides = []): FonepayDriver
{
    test()->configureDriver('fonepay', array_merge(['merchant_code' => 'NBQM', 'secret_key' => FONEPAY_SECRET], $overrides));

    return app(EPayManager::class)->driver('fonepay');
}

function fonepayDv(array $data, array $keys): string
{
    return hash_hmac('sha512', implode(',', array_map(fn ($k) => (string) ($data[$k] ?? ''), $keys)), FONEPAY_SECRET);
}

function signedCallback(array $overrides = []): array
{
    $payload = array_merge([
        'PRN' => 'TEST-1', 'PID' => 'NBQM', 'PS' => 'true', 'RC' => 'successful', 'UID' => '123456789',
        'BC' => 'NBQM', 'INI' => 'E-Pay', 'P_AMT' => '100.00', 'R_AMT' => '100.00',
    ], $overrides);
    $payload['DV'] = $overrides['DV'] ?? fonepayDv($payload, FonepayDriver::CALLBACK_SIGNED);

    return $payload;
}

beforeEach(function () {
    Carbon::setTestNow('2025-01-02 10:00:00');
    // Unit tests have no inbound request, so url() would resolve to http://localhost.
    URL::forceRootUrl('https://shop.test');
    URL::forceScheme('https');
});
afterEach(fn () => Carbon::setTestNow());

it('is resolved with the right identity and advertises QR only when QR credentials exist', function () {
    expect(fonepay()->name())->toBe(Provider::Fonepay)
        ->and(fonepay()->supports(Capability::Qr))->toBeFalse()
        ->and(fonepay(['qr_username' => 'bijayk', 'qr_password' => 'password'])->supports(Capability::Qr))->toBeTrue();
});

it('throws ConfigurationException when credentials are missing', function () {
    expect(fn () => fonepay(['secret_key' => '']))->toThrow(ConfigurationException::class, 'secret_key');
});

it('initiate builds a GET redirect whose DV matches the precomputed HMAC-SHA512', function () {
    $redirect = fonepay()->initiate(new PaymentRequest(
        amount: Money::rupees(100),
        reference: 'TEST-1',
        description: 'r1',
        meta: ['remarks2' => 'r2'],
    ));

    $f = $redirect->fields;
    expect($redirect->method)->toBe('GET')
        ->and($redirect->url)->toBe(FONEPAY_REQUEST)
        ->and($redirect->reference)->toBe('TEST-1')
        ->and(array_keys($f))->toBe(['PID', 'MD', 'AMT', 'CRN', 'DT', 'R1', 'R2', 'RU', 'PRN', 'DV'])
        ->and($f['PID'])->toBe('NBQM')
        ->and($f['MD'])->toBe('P')
        ->and($f['AMT'])->toBe('100.00')
        ->and($f['CRN'])->toBe('NPR')
        ->and($f['DT'])->toBe('01/02/2025')
        ->and($f['R1'])->toBe('r1')
        ->and($f['R2'])->toBe('r2')
        ->and($f['RU'])->toBe('https://shop.test/epay/callback/fonepay')
        ->and($f['PRN'])->toBe('TEST-1');

    $computed = hash_hmac('sha512', 'NBQM,P,TEST-1,100.00,NPR,01/02/2025,r1,r2,https://shop.test/epay/callback/fonepay', FONEPAY_SECRET);
    expect($computed)->toBe(FONEPAY_EXPECTED_DV)
        ->and($f['DV'])->toBe(FONEPAY_EXPECTED_DV)
        ->and($redirect->fullUrl())->toStartWith(FONEPAY_REQUEST.'?PID=NBQM&MD=P&AMT=100.00')
        ->and($redirect->fullUrl())->toContain('DV='.FONEPAY_EXPECTED_DV);
});

it('formats fractional amounts with two decimals and honours the configured return_url', function () {
    $redirect = fonepay(['return_url' => 'https://shop.test/custom-return'])
        ->initiate(PaymentRequest::make(Money::rupees('10.5'), 'TEST-2'));

    expect($redirect->fields['AMT'])->toBe('10.50')
        ->and($redirect->fields['RU'])->toBe('https://shop.test/custom-return')
        ->and($redirect->fields['R2'])->toBe('N/A');
});

it('uses live endpoints in live mode', function () {
    expect(fonepay(['mode' => 'live'])->initiate(PaymentRequest::make(Money::rupees(1), 'TEST-3'))->url)
        ->toBe('https://clientapi.fonepay.com/api/merchantRequest');
});

it('accepts a correctly signed success callback as a provisional, unverified result', function () {
    $driver = fonepay();
    $payload = signedCallback();

    expect($driver->referenceFromCallback($payload))->toBe('TEST-1');

    $result = $driver->handleCallback($payload);
    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('TEST-1')
        ->and($result->providerReference)->toBe('123456789')
        ->and($result->amount?->paisa)->toBe(10000)
        ->and($result->meta['bank_id'])->toBe('NBQM');
});

it('throws InvalidSignatureException on a tampered callback', function (array $tamper) {
    $payload = signedCallback();
    $payload = array_merge($payload, $tamper);

    expect(fn () => fonepay()->handleCallback($payload))->toThrow(InvalidSignatureException::class);
})->with([
    'amount changed' => [['P_AMT' => '1.00']],
    'status flipped' => [['PS' => 'true', 'RC' => 'successful', 'DV' => str_repeat('0', 128)]],
    'DV missing' => [['DV' => '']],
    'PRN swapped' => [['PRN' => 'OTHER']],
]);

it('maps callback statuses', function (array $overrides, PaymentStatus $expected, bool $verified) {
    $result = fonepay()->handleCallback(signedCallback($overrides));

    expect($result->status)->toBe($expected)->and($result->verified)->toBe($verified);
})->with([
    'PS=true RC=successful' => [['PS' => 'true', 'RC' => 'successful'], PaymentStatus::Completed, false],
    'PS=success RC=successful (SDK variant)' => [['PS' => 'success', 'RC' => 'successful'], PaymentStatus::Completed, false],
    'uppercase DV as Fonepay sends it' => [['DV' => strtoupper(fonepayDv(signedCallback(), FonepayDriver::CALLBACK_SIGNED))], PaymentStatus::Completed, false],
    'PS=false' => [['PS' => 'false', 'RC' => 'failed'], PaymentStatus::Failed, false],
    'RC=cancelled' => [['PS' => 'false', 'RC' => 'cancelled'], PaymentStatus::Cancelled, true],
    'PS=true unknown RC' => [['PS' => 'true', 'RC' => 'weird'], PaymentStatus::Pending, false],
]);

it('verify calls verificationMerchant with BID/UID from the callback and a correct DV', function () {
    Http::fake([FONEPAY_VERIFY.'*' => Http::response(jsonFixture('bank/fonepay/verify_success.json'))]);

    $result = fonepay()->verify('TEST-1', Money::rupees(100), ['callback' => signedCallback()]);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->amount?->paisa)->toBe(10000)
        ->and($result->providerReference)->toBe('123456789')
        ->and($result->meta['bank_id'])->toBe('NBQM')
        ->and($result->paidAt)->not->toBeNull();

    $expectedDv = hash_hmac('sha512', 'NBQM,100.00,TEST-1,NBQM,123456789', FONEPAY_SECRET);
    Http::assertSent(function (Request $request) use ($expectedDv) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

        return $request->method() === 'GET'
            && str_starts_with($request->url(), FONEPAY_VERIFY.'?')
            && $q === ['PRN' => 'TEST-1', 'PID' => 'NBQM', 'BID' => 'NBQM', 'AMT' => '100.00', 'UID' => '123456789', 'DV' => $expectedDv];
    });
});

it('verify accepts bid / uid / amount passed directly in context', function () {
    Http::fake([FONEPAY_VERIFY.'*' => Http::response(jsonFixture('bank/fonepay/verify_success.json'))]);

    $result = fonepay()->verify('TEST-1', null, ['bid' => 'NBQM', 'provider_reference' => '123456789', 'amount' => 10000]);

    expect($result->status)->toBe(PaymentStatus::Completed);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'UID=123456789') && str_contains($r->url(), 'AMT=100.00'));
});

it('maps each verification response', function (string $fixture, PaymentStatus $expected) {
    Http::fake([FONEPAY_VERIFY.'*' => Http::response(jsonFixture("bank/fonepay/{$fixture}.json"))]);

    $result = fonepay()->verify('TEST-1', Money::rupees(100), ['callback' => signedCallback()]);

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    'success → completed' => ['verify_success', PaymentStatus::Completed],
    'failed → failed' => ['verify_failed', PaymentStatus::Failed],
    'cancelled message → cancelled' => ['verify_cancelled', PaymentStatus::Cancelled],
]);

it('parses the XML body that verificationMerchant really returns', function (string $fixture, PaymentStatus $expected) {
    Http::fake([FONEPAY_VERIFY.'*' => Http::response(xmlFixture("bank/fonepay/{$fixture}.xml"), 200, ['Content-Type' => 'application/xml'])]);

    $result = fonepay()->verify('TEST-1', Money::rupees(100), ['callback' => signedCallback()]);

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue()->and($result->raw['success'])->toBeString();
    if ($expected === PaymentStatus::Completed) {
        expect($result->amount?->paisa)->toBe(10000)->and($result->message)->toBe('Transaction Successful');
    }
})->with([
    'xml success' => ['verify_success', PaymentStatus::Completed],
    'xml failed' => ['verify_failed', PaymentStatus::Failed],
]);

it('returns ambiguous when the verification response has no success flag', function () {
    Http::fake([FONEPAY_VERIFY.'*' => Http::response(['message' => 'try later'], 200)]);

    expect(fonepay()->verify('TEST-1', Money::rupees(100), ['callback' => signedCallback()])->status)->toBe(PaymentStatus::Ambiguous);
});

it('throws AmountMismatchException when the verified amount differs from the expected amount', function () {
    Http::fake([FONEPAY_VERIFY.'*' => Http::response(jsonFixture('bank/fonepay/verify_success.json'))]);

    fonepay()->verify('TEST-1', Money::rupees(999), ['callback' => signedCallback()]);
})->throws(AmountMismatchException::class);

it('throws GatewayException when BID / UID are not available', function () {
    Http::fake();

    expect(fn () => fonepay()->verify('TEST-1', Money::rupees(100)))->toThrow(GatewayException::class, 'BID')
        ->and(fn () => fonepay()->verify('TEST-1', Money::rupees(100), ['callback' => ['PRN' => 'TEST-1']]))->toThrow(GatewayException::class);
    Http::assertNothingSent();
});

it('throws GatewayException on a non-JSON error response', function () {
    Http::fake([FONEPAY_VERIFY.'*' => Http::response('Bad Gateway', 502)]);

    expect(fn () => fonepay()->verify('TEST-1', Money::rupees(100), ['callback' => signedCallback()]))->toThrow(GatewayException::class);
});

// ---------------------------------------------------------------- dynamic QR

function fonepayQr(): FonepayDriver
{
    return fonepay(['qr_username' => 'bijayk', 'qr_password' => 'password']);
}

it('generateQr posts the documented body with an HMAC over "AMOUNT,PRN,MERCHANT-CODE,REMARKS1,REMARKS2"', function () {
    Http::fake([FONEPAY_QR => Http::response(jsonFixture('bank/fonepay/qr_generate.json'))]);

    $qr = fonepayQr()->generateQr(new PaymentRequest(Money::rupees(14), 'TEST-1', 'test1', meta: ['remarks2' => 'test2']));

    expect($qr)->toBeInstanceOf(QrPayload::class)
        ->and($qr->reference)->toBe('TEST-1')
        ->and($qr->qrString)->toStartWith('000201010212')
        ->and($qr->imageDataUri)->toBeNull()
        ->and($qr->raw['thirdpartyQrWebSocketUrl'])->toStartWith('wss://');

    Http::assertSent(function (Request $r) {
        $b = $r->data();

        return $r->url() === FONEPAY_QR
            && $r->method() === 'POST'
            && $b['amount'] === '14'
            && $b['prn'] === 'TEST-1'
            && $b['merchantCode'] === 'NBQM'
            && $b['remarks1'] === 'test1' && $b['remarks2'] === 'test2'
            && $b['username'] === 'bijayk' && $b['password'] === 'password'
            && $b['dataValidation'] === hash_hmac('sha512', '14,TEST-1,NBQM,test1,test2', FONEPAY_SECRET);
    });
});

it('generateQr throws GatewayException on the documented 406 error body or without QR credentials', function () {
    Http::fake([FONEPAY_QR => Http::response(jsonFixture('bank/fonepay/qr_error.json'), 406)]);

    expect(fn () => fonepayQr()->generateQr(PaymentRequest::make(Money::rupees(14), 'TEST-1')))->toThrow(GatewayException::class, 'Data Validation Failed')
        ->and(fn () => fonepay(['qr_username' => null, 'qr_password' => null])->generateQr(PaymentRequest::make(Money::rupees(14), 'TEST-1')))->toThrow(GatewayException::class, 'qr_username');
});

it('qrStatus signs "PRN,MERCHANT-CODE" and maps paymentStatus', function (string $fixture, PaymentStatus $expected) {
    Http::fake([FONEPAY_QR_STATUS => Http::response(jsonFixture("bank/fonepay/{$fixture}.json"))]);

    $result = fonepayQr()->qrStatus('TEST-1', Money::rupees(14));

    expect($result->status)->toBe($expected)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->not->toBeNull();
    if ($expected === PaymentStatus::Completed) {
        expect($result->amount)->toBeNull()
            ->and($result->meta['amount_unverified'] ?? false)->toBeTrue();
    }

    Http::assertSent(fn (Request $r) => $r->url() === FONEPAY_QR_STATUS
        && $r['dataValidation'] === hash_hmac('sha512', 'TEST-1,NBQM', FONEPAY_SECRET)
        && $r['username'] === 'bijayk');
})->with([
    'success' => ['qr_status_success', PaymentStatus::Completed],
    'failed' => ['qr_status_failed', PaymentStatus::Failed],
]);

it('verify falls back to the QR status API when there is no callback data and QR is configured', function () {
    Http::fake([FONEPAY_QR_STATUS => Http::response(jsonFixture('bank/fonepay/qr_status_success.json'))]);

    $result = fonepayQr()->verify('TEST-1', Money::rupees(14));

    expect($result->status)->toBe(PaymentStatus::Completed)->and($result->providerReference)->toBe('17404');
    Http::assertSent(fn (Request $r) => $r->url() === FONEPAY_QR_STATUS);
});
