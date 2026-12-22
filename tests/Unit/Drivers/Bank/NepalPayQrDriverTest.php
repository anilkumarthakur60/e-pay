<?php

use Anil\EPay\Contracts\SupportsQr;
use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\Drivers\Bank\NepalPayQrDriver;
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
use Anil\EPay\Signers\RsaSigner;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

const NPQR_CERTS = __DIR__.'/../../../Fixtures/certs';

const NPQR_GENERATE = 'https://uat.connectips.com/qr/generateQR';

const NPQR_REPORT = 'https://uat.connectips.com/nQR/v1/merchanttxnreport';

const NPQR_TRACE = '2501020000001900KIY';

function nepalPayQrConfig(array $overrides = []): array
{
    return array_merge([
        'acquirer_id' => '00001701',
        'merchant_id' => '17012UVSTIR',
        'merchant_name' => 'BBSM',
        'merchant_category_code' => '5411',
        'merchant_city' => 'KATHMANDU',
        'merchant_country' => 'NP',
        'merchant_postal_code' => '44600',
        'store_label' => 'Main Store',
        'user_id' => 'npiuser',
        'api_username' => 'bbsm_api',
        'api_password' => 's3cret',
        'pfx_path' => NPQR_CERTS.'/test.pfx',
        'pfx_password' => 'test1234',
        // In tests NCHL "signs" with our own fixture key, so its public cert is our cert.
        'nchl_public_cert' => NPQR_CERTS.'/test.cert.pem',
        'webhook_username' => 'nchl',
        'webhook_password' => 'hook-pass',
        'qr_page_url' => 'https://shop.test/qr',
    ], $overrides);
}

function nepalPayQr(array $overrides = []): NepalPayQrDriver
{
    test()->configureDriver('nepalpayqr', nepalPayQrConfig($overrides));

    return app(EPayManager::class)->driver('nepalpayqr');
}

function npqrVerifier(): RsaSigner
{
    return RsaSigner::publicOnly((string) file_get_contents(NPQR_CERTS.'/test.pub.pem'));
}

function npqrNchlSign(string $message): string
{
    return RsaSigner::fromPem((string) file_get_contents(NPQR_CERTS.'/test.key.pem'))->signBase64($message);
}

/** A confirm-payment call as NPI would make it: JSON body with an embedded signature, Basic auth. */
function npqrWebhook(array $payload, ?string $user = 'nchl', ?string $pass = 'hook-pass'): Request
{
    $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '10.0.0.1'];
    if ($user !== null) {
        $server['PHP_AUTH_USER'] = $user;
        $server['PHP_AUTH_PW'] = (string) $pass;
    }

    return Request::create('/epay/webhook/nepalpayqr', 'POST', [], [], [], $server, json_encode($payload, JSON_THROW_ON_ERROR));
}

function signedNpqrWebhook(array $overrides = []): array
{
    $payload = array_merge(jsonFixture('bank/nepalpayqr/webhook_success.json'), $overrides);
    $payload['signature'] = npqrNchlSign(NepalPayQrDriver::webhookMessage($payload));

    return $payload;
}

beforeEach(fn () => Carbon::setTestNow('2025-01-02 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('is resolved with the right identity and advertises QR + webhook', function () {
    $driver = nepalPayQr();

    expect($driver)->toBeInstanceOf(NepalPayQrDriver::class)
        ->and($driver)->toBeInstanceOf(SupportsQr::class)
        ->and($driver)->toBeInstanceOf(SupportsWebhook::class)
        ->and($driver->name())->toBe(Provider::NepalPayQr)
        ->and($driver->supports(Capability::Qr))->toBeTrue()
        ->and($driver->supports(Capability::Webhook))->toBeTrue();
});

it('throws ConfigurationException listing the missing NPI merchant keys', function () {
    expect(fn () => nepalPayQr(['acquirer_id' => null, 'user_id' => '']))
        ->toThrow(ConfigurationException::class, 'acquirer_id');
});

it('generateQr posts the official generateQR body with Basic auth and a token over the ", "-joined string', function () {
    Http::fake([NPQR_GENERATE => Http::response(jsonFixture('bank/nepalpayqr/qr_generate.json'))]);

    $qr = nepalPayQr()->generateQr(new PaymentRequest(Money::rupees('250.75'), 'ORDER-1', 'Table 4'));

    expect($qr)->toBeInstanceOf(QrPayload::class)
        ->and($qr->reference)->toBe('ORDER-1')
        ->and($qr->qrString)->toStartWith('00020100020101021229270023NCHL')
        ->and($qr->providerReference)->toBe(NPQR_TRACE)
        ->and($qr->imageDataUri)->toStartWith('data:image/png;base64,iVBOR')
        ->and($qr->raw['responseCode'])->toBe('000');

    Http::assertSent(function (ClientRequest $r) {
        $b = $r->data();
        $message = NepalPayQrDriver::qrTokenString('00001701', '17012UVSTIR', '5411', '250.75', 'ORDER-1', 'npiuser');

        return $r->url() === NPQR_GENERATE
            && $r->method() === 'POST'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('bbsm_api:s3cret'))
            && $b['pointOfInitialization'] === 12
            && $b['acquirerId'] === '00001701'
            && $b['merchantId'] === '17012UVSTIR'
            && $b['merchantName'] === 'BBSM'
            && $b['merchantCategoryCode'] === 5411
            && $b['merchantCity'] === 'KATHMANDU'
            && $b['merchantCountry'] === 'NP'
            && $b['merchantPostalCode'] === '44600'
            && $b['transactionCurrency'] === 524
            && $b['transactionAmount'] === 250.75          // NPR with two decimals, not paisa
            && $b['billNumber'] === 'ORDER-1'
            && $b['referenceLabel'] === 'ORDER-1'
            && $b['storeLabel'] === 'Main Store'
            && $b['purposeOfTransaction'] === 'Table 4'
            && $b['qrImage'] === true
            && $message === '00001701, 17012UVSTIR, 5411, 524, 250.75, ORDER-1, npiuser'
            && npqrVerifier()->verifyBase64($message, $b['token']);
    });
});

it('generateQr returns no image when qrImage=false and the API sends only the string', function () {
    Http::fake([NPQR_GENERATE => Http::response(jsonFixture('bank/nepalpayqr/qr_generate_string_only.json'))]);

    $qr = nepalPayQr(['qr_image' => false])->generateQr(PaymentRequest::make(Money::rupees(10), 'ORDER-1'));

    expect($qr->imageDataUri)->toBeNull()->and($qr->providerReference)->toBe('2501020000001901KIY');
    Http::assertSent(fn (ClientRequest $r) => $r['qrImage'] === false);
});

it('generateQr throws GatewayException on the documented error bodies', function (string $fixture, int $http, string $contains) {
    Http::fake([NPQR_GENERATE => Http::response(jsonFixture("bank/nepalpayqr/{$fixture}.json"), $http)]);

    expect(fn () => nepalPayQr()->generateQr(PaymentRequest::make(Money::rupees(10), 'ORDER-1')))
        ->toThrow(GatewayException::class, $contains);
})->with([
    'E003 invalid token' => ['qr_invalid_token', 200, 'INVALID TOKEN'],
    '400 parameter validation' => ['qr_validation_error', 400, 'PARAMETER VALIDATION ERROR'],
]);

it('rejects a reference longer than the 25-character billNumber limit', function () {
    Http::fake();

    expect(fn () => nepalPayQr()->generateQr(PaymentRequest::make(Money::rupees(1), str_repeat('A', 26))))
        ->toThrow(InvalidArgumentException::class, 'billNumber');
    Http::assertNothingSent();
});

it('initiate issues the QR and redirects to the app qr_page_url with ?reference=', function () {
    Http::fake([NPQR_GENERATE => Http::response(jsonFixture('bank/nepalpayqr/qr_generate.json'))]);

    $redirect = nepalPayQr(['qr_page_url' => 'https://shop.test/qr?lang=np'])->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-1'));

    expect($redirect->method)->toBe('GET')
        ->and($redirect->url)->toBe('https://shop.test/qr?lang=np&reference=ORDER-1')
        ->and($redirect->providerReference)->toBe(NPQR_TRACE)
        ->and($redirect->meta['qr_string'])->toStartWith('000201')
        ->and($redirect->meta['qr_image'])->toStartWith('data:image/png;base64,')
        ->and($redirect->meta['validation_trace_id'])->toBe(NPQR_TRACE);
});

it('initiate throws ConfigurationException without qr_page_url', function () {
    Http::fake([NPQR_GENERATE => Http::response(jsonFixture('bank/nepalpayqr/qr_generate.json'))]);

    expect(fn () => nepalPayQr(['qr_page_url' => null])->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-1')))
        ->toThrow(ConfigurationException::class, 'qr_page_url');
});

it('uses live endpoints in live mode', function () {
    Http::fake(['https://connectips.com/qr/generateQR' => Http::response(jsonFixture('bank/nepalpayqr/qr_generate.json'))]);

    nepalPayQr(['mode' => 'live'])->generateQr(PaymentRequest::make(Money::rupees(10), 'ORDER-1'));

    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://connectips.com/qr/generateQR');
});

// ---------------------------------------------------------------- verify (merchanttxnreport)

it('verify posts merchanttxnreport with the validationTraceId and maps debit/credit statuses', function (string $fixture, PaymentStatus $expected) {
    Http::fake([NPQR_REPORT => Http::response(jsonFixture("bank/nepalpayqr/{$fixture}.json"))]);

    $result = nepalPayQr()->verify('ORDER-1', Money::rupees('250.75'), ['provider_reference' => NPQR_TRACE]);

    expect($result->status)->toBe($expected)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->toBe(NPQR_TRACE);
    if ($expected === PaymentStatus::Completed) {
        expect($result->amount?->paisa)->toBe(25075)->and($result->meta['nqr_txn_id'])->toBe('2501020000059575KMB');
    }

    Http::assertSent(fn (ClientRequest $r) => $r->url() === NPQR_REPORT
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('bbsm_api:s3cret'))
        && $r['validationTraceId'] === NPQR_TRACE
        && $r['merchantId'] === '17012UVSTIR'
        && $r['acquirerId'] === '00001701');
})->with([
    'debit 000 + credit DEFER → completed' => ['report_success', PaymentStatus::Completed],
    'failed attempt then paid → completed' => ['report_retry_after_failure', PaymentStatus::Completed],
    'debit 000 + credit ENTR → pending' => ['report_credit_pending', PaymentStatus::Pending],
    'debit rejected → failed' => ['report_failed', PaymentStatus::Failed],
    'no records yet → pending' => ['report_empty', PaymentStatus::Pending],
]);

it('verify throws GatewayException on an error body or when the validationTraceId is missing', function () {
    Http::fake([NPQR_REPORT => Http::response(jsonFixture('bank/nepalpayqr/report_error.json'))]);

    expect(fn () => nepalPayQr()->verify('ORDER-1', null, ['provider_reference' => NPQR_TRACE]))->toThrow(GatewayException::class, 'RECORD NOT FOUND')
        ->and(fn () => nepalPayQr()->verify('ORDER-1'))->toThrow(GatewayException::class, 'validationTraceId');
});

it('verify throws AmountMismatchException when the reported amount differs', function () {
    Http::fake([NPQR_REPORT => Http::response(jsonFixture('bank/nepalpayqr/report_success.json'))]);

    nepalPayQr()->verify('ORDER-1', Money::rupees(999), ['provider_reference' => NPQR_TRACE]);
})->throws(AmountMismatchException::class);

it('statusFromRecord follows the official finality rule', function (string $debit, string $credit, PaymentStatus $expected) {
    expect(NepalPayQrDriver::statusFromRecord(['debitStatus' => $debit, 'creditStatus' => $credit]))->toBe($expected);
})->with([
    ['000', '000', PaymentStatus::Completed],
    ['000', 'DEFER', PaymentStatus::Completed],
    ['000', '999', PaymentStatus::Completed],
    ['000', 'ENTR', PaymentStatus::Pending],
    ['ENTR', '', PaymentStatus::Pending],
    ['999', '', PaymentStatus::Failed],
    ['1000', '1000', PaymentStatus::Failed],
]);

// ---------------------------------------------------------------- webhook (confirm-payment)

it('accepts a confirm-payment webhook signed over the official string and carrying the Basic credentials', function () {
    $payload = signedNpqrWebhook();
    $driver = nepalPayQr();

    expect(NepalPayQrDriver::webhookMessage($payload))->toBe('ORDER-1,17012UVSTIR,BBSM,PAY-REF-001,MB,9800000000,5005')
        ->and($driver->verifyWebhookSignature(npqrWebhook($payload)))->toBeTrue();

    $result = $driver->handleWebhook(npqrWebhook($payload));
    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->reference)->toBe('ORDER-1')
        ->and($result->providerReference)->toBe(NPQR_TRACE)
        ->and($result->amount?->paisa)->toBe(25075)
        ->and($result->fee?->paisa)->toBe(0)
        ->and($result->paidAt?->format('Y-m-d H:i:s'))->toBe('2025-01-02 10:05:00')
        ->and($result->meta['payment_ref'])->toBe('PAY-REF-001')
        ->and($result->meta['channel'])->toBe('MB');

    // The reply NPI expects, signed with the merchant PFX over "txnDate,status,message,merchantBillNo,paymentRef".
    $reply = $result->meta['webhook_response'];
    expect($reply['status'])->toBe('SUCCESS')
        ->and($reply['merchantBillNo'])->toBe('ORDER-1')
        ->and($reply['paymentRef'])->toBe('PAY-REF-001')
        ->and($reply['txnDate'])->toBe('2025-01-02 10:00:00')
        ->and(npqrVerifier()->verifyBase64(NepalPayQrDriver::webhookResponseMessage($reply), $reply['signature']))->toBeTrue();
});

it('maps PENDING and FAILED webhook statuses', function (string $native, PaymentStatus $expected) {
    $result = nepalPayQr()->handleWebhook(npqrWebhook(signedNpqrWebhook(['status' => $native])));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    ['PENDING', PaymentStatus::Pending],
    ['FAILED', PaymentStatus::Failed],
]);

it('rejects a webhook with a tampered body, a bad signature, no signature or wrong Basic credentials', function () {
    $driver = nepalPayQr();
    $payload = signedNpqrWebhook();

    $tampered = $payload;
    $tampered['paymentRef'] = 'OTHER';
    $noSig = $payload;
    $noSig['signature'] = '';
    $badSig = $payload;
    $badSig['signature'] = 'bm90IGEgc2ln';

    expect($driver->verifyWebhookSignature(npqrWebhook($tampered)))->toBeFalse()
        ->and($driver->verifyWebhookSignature(npqrWebhook($badSig)))->toBeFalse()
        ->and($driver->verifyWebhookSignature(npqrWebhook($noSig)))->toBeFalse()
        ->and($driver->verifyWebhookSignature(npqrWebhook($payload, 'nchl', 'wrong')))->toBeFalse()
        ->and($driver->verifyWebhookSignature(npqrWebhook($payload, null)))->toBeFalse();

    // The amount is not part of the signed string, so a changed amount still validates: the controller
    // re-verifies through merchanttxnreport, which asserts the amount.
    $result = $driver->handleWebhook(npqrWebhook($tampered));
    expect($result->verified)->toBeFalse()->and($result->status)->toBe(PaymentStatus::Completed);
});

it('skips the Basic auth check when no webhook credentials are configured', function () {
    $payload = signedNpqrWebhook();

    expect(nepalPayQr(['webhook_username' => null, 'webhook_password' => null])->verifyWebhookSignature(npqrWebhook($payload, null)))->toBeTrue();
});

it('treats every webhook as unsigned when nchl_public_cert is not configured', function () {
    $payload = signedNpqrWebhook();
    $driver = nepalPayQr(['nchl_public_cert' => null]);

    expect($driver->verifyWebhookSignature(npqrWebhook($payload)))->toBeFalse()
        ->and($driver->handleWebhook(npqrWebhook($payload))->verified)->toBeFalse();
});

it('throws ConfigurationException when nchl_public_cert points to a missing file', function () {
    $driver = nepalPayQr(['nchl_public_cert' => NPQR_CERTS.'/missing.pem']);

    expect(fn () => $driver->verifyWebhookSignature(npqrWebhook(['signature' => 'x'])))->toThrow(ConfigurationException::class);
});

it('does not expose the signer or credentials through var_dump', function () {
    ob_start();
    var_dump(nepalPayQr());
    $dump = ob_get_clean();

    expect($dump)->not->toContain('s3cret')->not->toContain('test1234')->not->toContain('hook-pass');
});
