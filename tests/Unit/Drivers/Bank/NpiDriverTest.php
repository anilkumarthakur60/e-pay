<?php

use Anil\EPay\Drivers\Bank\NpiDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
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
use Illuminate\Support\Facades\URL;

const NPI_CERTS = __DIR__.'/../../../Fixtures/certs';

const NPI_INIT = 'https://uat.connectips.com/npi/api/v1/payment/init';

const NPI_STATUS = 'https://uat.connectips.com/npi/api/v1/payment/status';

function npiConfig(array $overrides = []): array
{
    return array_merge([
        'merchant_id' => '123',
        'app_id' => 'MER-123-APP-1',
        'app_name' => 'E-Pay Shop',
        'app_password' => 's3cret',
        'pfx_path' => NPI_CERTS.'/test.pfx',
        'pfx_password' => 'test1234',
        // In tests NCHL "signs" with our own fixture key, so its public cert is our cert.
        'nchl_public_cert' => NPI_CERTS.'/test.cert.pem',
    ], $overrides);
}

function npi(array $overrides = []): NpiDriver
{
    test()->configureDriver('npi', npiConfig($overrides));

    return app(EPayManager::class)->driver('npi');
}

function npiVerifier(): RsaSigner
{
    return RsaSigner::publicOnly((string) file_get_contents(NPI_CERTS.'/test.pub.pem'));
}

function nchlSign(string $message): string
{
    return RsaSigner::fromPem((string) file_get_contents(NPI_CERTS.'/test.key.pem'))->signBase64($message);
}

/** Build a webhook request as NCHL would send it: JSON body, signature in a header over the raw body. */
function webhookRequest(array $payload, ?string $headerSignature = null, array $headers = []): Request
{
    $json = json_encode($payload, JSON_THROW_ON_ERROR);
    $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '10.0.0.1'];
    foreach ($headers as $k => $v) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
    }
    if ($headerSignature !== null) {
        $server['HTTP_X_NCHL_SIGNATURE'] = $headerSignature;
    }

    return Request::create('/epay/webhook/npi', 'POST', [], [], [], $server, $json);
}

beforeEach(function () {
    Carbon::setTestNow('2025-01-02 10:00:00');
    // Unit tests have no inbound request, so url() would resolve to http://localhost.
    URL::forceRootUrl('https://shop.test');
    URL::forceScheme('https');
});
afterEach(fn () => Carbon::setTestNow());

it('is resolved with the right identity and capabilities', function () {
    $driver = npi();

    expect($driver->name())->toBe(Provider::Npi)
        ->and($driver->supports(Capability::Webhook))->toBeTrue()
        ->and($driver->supports(Capability::Qr))->toBeFalse();
});

it('throws ConfigurationException for missing credentials', function () {
    expect(fn () => npi(['merchant_id' => null]))->toThrow(ConfigurationException::class, 'merchant_id');
});

it('initiate posts a signed init request and redirects to the returned paymentUrl', function () {
    Http::fake([NPI_INIT => Http::response(jsonFixture('bank/npi/init_success.json'))]);

    $redirect = npi()->initiate(new PaymentRequest(Money::rupees(100), 'ORDER-1', 'Order one'));

    expect($redirect->method)->toBe('GET')
        ->and($redirect->url)->toBe('https://uat.connectips.com/npi/pay/abc123')
        ->and($redirect->reference)->toBe('ORDER-1')
        ->and($redirect->providerReference)->toBe('NPI-TXN-001')
        ->and($redirect->expiresAt?->toIso8601String())->toBe('2025-01-02T10:30:00+05:45');

    Http::assertSent(function (ClientRequest $r) {
        $b = $r->data();
        $message = 'MERCHANTID=123,APPID=MER-123-APP-1,APPNAME=E-Pay Shop,REFERENCEID=ORDER-1,TXNDATE=02-01-2025,TXNCRNCY=NPR,TXNAMT=10000,REMARKS=Order one,PARTICULARS=Order one,TOKEN=TOKEN';

        return $r->url() === NPI_INIT
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('MER-123-APP-1:s3cret'))
            && $b['merchantId'] === '123' && $b['appId'] === 'MER-123-APP-1' && $b['appName'] === 'E-Pay Shop'
            && $b['referenceId'] === 'ORDER-1' && $b['txnDate'] === '02-01-2025'
            && $b['txnCurrency'] === 'NPR' && $b['txnAmount'] === 10000
            && $b['returnUrl'] === 'https://shop.test/epay/callback/npi'
            && npiVerifier()->verifyBase64($message, $b['token']);
    });
});

it('initiate throws GatewayException when no paymentUrl comes back', function () {
    Http::fake([NPI_INIT => Http::response(jsonFixture('bank/npi/init_failed.json'), 400)]);

    expect(fn () => npi()->initiate(PaymentRequest::make(Money::rupees(100), 'ORDER-1')))
        ->toThrow(GatewayException::class, 'Invalid token');
});

it('uses live endpoints in live mode', function () {
    Http::fake(['https://npi.connectips.com/api/v1/payment/init' => Http::response(jsonFixture('bank/npi/init_success.json'))]);

    npi(['mode' => 'live', 'allow_live' => true])->initiate(PaymentRequest::make(Money::rupees(100), 'ORDER-1'));

    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://npi.connectips.com/api/v1/payment/init');
});

it('handles the return callback as provisional', function () {
    $driver = npi();

    expect($driver->referenceFromCallback(['referenceId' => 'ORDER-1']))->toBe('ORDER-1')
        ->and($driver->referenceFromCallback(['TXNID' => 'ORDER-2']))->toBe('ORDER-2');

    $pending = $driver->handleCallback(['referenceId' => 'ORDER-1', 'transactionId' => 'NPI-TXN-001']);
    expect($pending->status)->toBe(PaymentStatus::Pending)
        ->and($pending->verified)->toBeFalse()
        ->and($pending->providerReference)->toBe('NPI-TXN-001');

    $cancelled = $driver->handleCallback(['referenceId' => 'ORDER-1', 'status' => 'CANCELLED']);
    expect($cancelled->status)->toBe(PaymentStatus::Cancelled)->and($cancelled->verified)->toBeTrue();
});

it('verify posts a signed status request and maps each native status', function (string $fixture, PaymentStatus $expected) {
    Http::fake([NPI_STATUS => Http::response(jsonFixture("bank/npi/{$fixture}.json"))]);

    $result = npi()->verify('ORDER-1', Money::rupees(100));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
    if ($expected === PaymentStatus::Completed) {
        expect($result->amount?->paisa)->toBe(10000)->and($result->providerReference)->toBe('NPI-TXN-001');
    }

    Http::assertSent(fn (ClientRequest $r) => $r->url() === NPI_STATUS
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('MER-123-APP-1:s3cret'))
        && $r['referenceId'] === 'ORDER-1'
        && npiVerifier()->verifyBase64('MERCHANTID=123,APPID=MER-123-APP-1,REFERENCEID=ORDER-1', $r['token']));
})->with([
    'SUCCESS → completed' => ['status_success', PaymentStatus::Completed],
    'FAILED → failed' => ['status_failed', PaymentStatus::Failed],
    'PENDING → pending' => ['status_pending', PaymentStatus::Pending],
    'ERROR → ambiguous' => ['status_error', PaymentStatus::Ambiguous],
]);

it('throws AmountMismatchException on a wrong expected amount', function () {
    Http::fake([NPI_STATUS => Http::response(jsonFixture('bank/npi/status_success.json'))]);

    npi()->verify('ORDER-1', Money::rupees(999));
})->throws(AmountMismatchException::class);

it('accepts a webhook signed in the header over the raw body', function () {
    $payload = jsonFixture('bank/npi/webhook_success.json');
    $raw = json_encode($payload, JSON_THROW_ON_ERROR);
    $request = webhookRequest($payload, nchlSign($raw));

    $driver = npi();
    expect($driver->verifyWebhookSignature($request))->toBeTrue();

    $result = $driver->handleWebhook($request);
    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->reference)->toBe('ORDER-1')
        ->and($result->providerReference)->toBe('NPI-TXN-001')
        ->and($result->amount?->paisa)->toBe(10000);
});

it('accepts a webhook signed in the body over the canonical string', function () {
    $payload = jsonFixture('bank/npi/webhook_success.json');
    $payload['signature'] = nchlSign(NpiDriver::webhookMessage($payload));

    expect(NpiDriver::webhookMessage($payload))->toBe('MERCHANTID=123,APPID=MER-123-APP-1,REFERENCEID=ORDER-1,TXNAMT=10000,STATUS=SUCCESS')
        ->and(npi()->verifyWebhookSignature(webhookRequest($payload)))->toBeTrue();
});

it('rejects a webhook with a tampered body, a bad signature or no signature', function () {
    $payload = jsonFixture('bank/npi/webhook_success.json');
    $sig = nchlSign(json_encode($payload, JSON_THROW_ON_ERROR));
    $driver = npi();

    $tampered = $payload;
    $tampered['txnAmount'] = 1;

    expect($driver->verifyWebhookSignature(webhookRequest($tampered, $sig)))->toBeFalse()
        ->and($driver->verifyWebhookSignature(webhookRequest($payload, 'bm90IGEgc2ln')))->toBeFalse()
        ->and($driver->verifyWebhookSignature(webhookRequest($payload)))->toBeFalse();

    $result = $driver->handleWebhook(webhookRequest($tampered, $sig));
    expect($result->verified)->toBeFalse()->and($result->status)->toBe(PaymentStatus::Completed);
});

it('treats every webhook as unsigned when nchl_public_cert is not configured', function () {
    $payload = jsonFixture('bank/npi/webhook_success.json');
    $request = webhookRequest($payload, nchlSign(json_encode($payload, JSON_THROW_ON_ERROR)));

    $driver = npi(['nchl_public_cert' => null]);

    expect($driver->verifyWebhookSignature($request))->toBeFalse()
        ->and($driver->handleWebhook($request)->verified)->toBeFalse();
});

it('throws ConfigurationException when nchl_public_cert points to a missing file', function () {
    $driver = npi(['nchl_public_cert' => NPI_CERTS.'/missing.pem']);

    expect(fn () => $driver->verifyWebhookSignature(webhookRequest([], 'x')))->toThrow(ConfigurationException::class);
});

it('honours a custom webhook signature header name', function () {
    $payload = jsonFixture('bank/npi/webhook_success.json');
    $raw = json_encode($payload, JSON_THROW_ON_ERROR);

    $driver = npi(['webhook_signature_header' => 'X-Custom-Sig']);

    expect($driver->verifyWebhookSignature(webhookRequest($payload, null, ['X-Custom-Sig' => nchlSign($raw)])))->toBeTrue()
        ->and($driver->verifyWebhookSignature(webhookRequest($payload, nchlSign($raw))))->toBeFalse();
});
