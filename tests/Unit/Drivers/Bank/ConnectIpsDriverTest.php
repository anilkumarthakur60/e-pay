<?php

use Anil\EPay\Drivers\Bank\ConnectIpsDriver;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

const CIPS_CERTS = __DIR__.'/../../../Fixtures/certs';

const CIPS_VALIDATE = 'https://uat.connectips.com/connectipswebws/api/creditor/validatetxn';

const CIPS_DETAIL = 'https://uat.connectips.com/connectipswebws/api/creditor/gettxndetail';

function connectIpsConfig(array $overrides = []): array
{
    return array_merge([
        'merchant_id' => '123',
        'app_id' => 'MER-123-APP-1',
        'app_name' => 'E-Pay Shop',
        'app_password' => 's3cret',
        'pfx_path' => CIPS_CERTS.'/test.pfx',
        'pfx_password' => 'test1234',
    ], $overrides);
}

function connectIps(array $overrides = []): ConnectIpsDriver
{
    test()->configureDriver('connectips', connectIpsConfig($overrides));

    return app(EPayManager::class)->driver('connectips');
}

function publicVerifier(): RsaSigner
{
    return RsaSigner::publicOnly((string) file_get_contents(CIPS_CERTS.'/test.pub.pem'));
}

beforeEach(fn () => Carbon::setTestNow('2025-01-02 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('is resolved from the registry with the right identity', function () {
    $driver = connectIps();

    expect($driver)->toBeInstanceOf(ConnectIpsDriver::class)
        ->and($driver->name())->toBe(Provider::ConnectIps)
        ->and($driver->supports(Capability::Refund))->toBeFalse()
        ->and($driver->supports(Capability::Webhook))->toBeFalse();
});

it('throws ConfigurationException listing missing keys', function () {
    expect(fn () => connectIps(['pfx_path' => null, 'app_password' => '']))
        ->toThrow(ConfigurationException::class, 'pfx_path');
});

it('throws ConfigurationException for a wrong PFX password when first signing', function () {
    $driver = connectIps(['pfx_password' => 'wrong']);

    expect(fn () => $driver->initiate(PaymentRequest::make(Money::rupees(100), 'ORDER-1')))
        ->toThrow(ConfigurationException::class);
});

it('initiate builds a form POST with the spec fields and an RSA token that round-trips', function () {
    $redirect = connectIps()->initiate(new PaymentRequest(
        amount: Money::rupees('100.50'),
        reference: 'ORDER-1',
        description: 'Order #1 for a very long product description that exceeds fifty characters easily',
        meta: ['particulars' => 'Invoice 1'],
    ));

    expect($redirect->method)->toBe('POST')
        ->and($redirect->url)->toBe('https://uat.connectips.com/connectipswebgw/loginpage')
        ->and($redirect->reference)->toBe('ORDER-1');

    $f = $redirect->fields;
    expect(array_keys($f))->toBe(['MERCHANTID', 'APPID', 'APPNAME', 'TXNID', 'TXNDATE', 'TXNCRNCY', 'TXNAMT', 'REFERENCEID', 'REMARKS', 'PARTICULARS', 'TOKEN'])
        ->and($f['MERCHANTID'])->toBe('123')
        ->and($f['APPID'])->toBe('MER-123-APP-1')
        ->and($f['APPNAME'])->toBe('E-Pay Shop')
        ->and($f['TXNID'])->toBe('ORDER-1')
        ->and($f['TXNDATE'])->toBe('02-01-2025')
        ->and($f['TXNCRNCY'])->toBe('NPR')
        ->and($f['TXNAMT'])->toBe('10050')   // paisa, not rupees
        ->and($f['REFERENCEID'])->toBe('ORDER-1')
        ->and(strlen($f['REMARKS']))->toBe(50)      // official limit 50
        ->and($f['PARTICULARS'])->toBe('Invoice 1');

    $message = ConnectIpsDriver::initiateMessage($f);
    expect($message)->toBe('MERCHANTID=123,APPID=MER-123-APP-1,APPNAME=E-Pay Shop,TXNID=ORDER-1,TXNDATE=02-01-2025,TXNCRNCY=NPR,TXNAMT=10050,REFERENCEID=ORDER-1,REMARKS='.$f['REMARKS'].',PARTICULARS=Invoice 1,TOKEN=TOKEN')
        ->and(publicVerifier()->verifyBase64($message, $f['TOKEN']))->toBeTrue()
        ->and(publicVerifier()->verifyBase64(str_replace('10050', '10051', $message), $f['TOKEN']))->toBeFalse();
});

it('cuts PARTICULARS at the official 100 characters, not 50', function () {
    $redirect = connectIps()->initiate(new PaymentRequest(Money::rupees(1), 'ORDER-1', str_repeat('P', 120)));

    expect(strlen($redirect->fields['PARTICULARS']))->toBe(100)
        ->and(strlen($redirect->fields['REMARKS']))->toBe(50);
});

it('uses the live login page in live mode', function () {
    $redirect = connectIps(['mode' => 'live'])->initiate(PaymentRequest::make(Money::rupees(1), 'ORDER-1'));

    expect($redirect->url)->toBe('https://login.connectips.com/connectipswebgw/loginpage');
});

it('rejects a reference longer than 20 characters instead of silently truncating', function () {
    expect(fn () => connectIps()->initiate(PaymentRequest::make(Money::rupees(1), str_repeat('A', 21))))
        ->toThrow(InvalidArgumentException::class, 'TXNID');
});

it('extracts the reference from the callback and returns a provisional pending result', function () {
    $driver = connectIps();

    expect($driver->referenceFromCallback(['TXNID' => 'ORDER-1']))->toBe('ORDER-1')
        ->and($driver->referenceFromCallback(['foo' => 'bar']))->toBeNull();

    $result = $driver->handleCallback(['TXNID' => 'ORDER-1']);
    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->verified)->toBeFalse()
        ->and($result->reference)->toBe('ORDER-1');

    $missing = $driver->handleCallback([]);
    expect($missing->status)->toBe(PaymentStatus::Failed)->and($missing->verified)->toBeFalse();
});

it('verify posts validatetxn with Basic auth and a token that round-trips', function () {
    Http::fake([CIPS_VALIDATE => Http::response(jsonFixture('bank/connectips/validate_success.json'))]);

    $result = connectIps()->verify('ORDER-1', Money::rupees(100));

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->amount?->paisa)->toBe(10000)
        ->and($result->providerReference)->toBe('ORDER-1')
        ->and($result->paidAt)->not->toBeNull()
        ->and($result->message)->toBe('TRANSACTION SUCCESSFUL');

    Http::assertSent(function (Request $request) {
        $body = $request->data();
        $message = ConnectIpsDriver::validationMessage('123', 'MER-123-APP-1', 'ORDER-1', 10000);

        return $request->url() === CIPS_VALIDATE
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('MER-123-APP-1:s3cret'))
            && $body['merchantId'] === 123          // official sample sends merchantId as a JSON integer
            && $body['appId'] === 'MER-123-APP-1'
            && $body['referenceId'] === 'ORDER-1'
            && $body['txnAmt'] === 10000
            && $message === 'MERCHANTID=123,APPID=MER-123-APP-1,REFERENCEID=ORDER-1,TXNAMT=10000'
            && publicVerifier()->verifyBase64($message, $body['token']);
    });
});

it('maps each native validatetxn status', function (string $fixture, PaymentStatus $expected) {
    Http::fake([CIPS_VALIDATE => Http::response(jsonFixture("bank/connectips/{$fixture}.json"))]);

    $result = connectIps()->verify('ORDER-1', Money::rupees(100));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
})->with([
    'SUCCESS → completed' => ['validate_success', PaymentStatus::Completed],
    'FAILED → failed' => ['validate_failed', PaymentStatus::Failed],
    'ERROR / TRANSACTION NOT FOUND → ambiguous' => ['validate_error', PaymentStatus::Ambiguous],
    'ERROR / TRANSACTION INCOMPLETE → ambiguous' => ['validate_incomplete', PaymentStatus::Ambiguous],
]);

it('reads the amount from the official txnAmt field even when it is formatted with decimals', function () {
    Http::fake([CIPS_VALIDATE => Http::response(jsonFixture('bank/connectips/txn_detail.json'))]);

    $result = connectIps()->verify('ORDER-1', Money::rupees(100));

    expect($result->status)->toBe(PaymentStatus::Completed)->and($result->amount?->paisa)->toBe(10000);
});

it('throws AmountMismatchException when the provider reports a different amount', function () {
    Http::fake([CIPS_VALIDATE => Http::response(jsonFixture('bank/connectips/validate_success.json'))]);

    connectIps()->verify('ORDER-1', Money::rupees(999));
})->throws(AmountMismatchException::class);

it('takes the amount from context when no expected amount is given', function () {
    Http::fake([CIPS_VALIDATE => Http::response(jsonFixture('bank/connectips/validate_success.json'))]);

    $byPaisa = connectIps()->verify('ORDER-1', null, ['amount' => 10000]);
    $byCallback = connectIps()->verify('ORDER-1', null, ['callback' => ['TXNID' => 'ORDER-1', 'TXNAMT' => '10000']]);

    expect($byPaisa->status)->toBe(PaymentStatus::Completed)
        ->and($byCallback->status)->toBe(PaymentStatus::Completed);
    Http::assertSent(fn (Request $r) => $r['txnAmt'] === 10000);
});

it('refuses to validate without an amount because connectIPS requires txnAmt', function () {
    Http::fake();

    expect(fn () => connectIps()->verify('ORDER-1'))->toThrow(GatewayException::class, 'txnAmt');
    Http::assertNothingSent();
});

it('status() delegates to verify() and therefore also needs the amount', function () {
    Http::fake([CIPS_VALIDATE => Http::response(jsonFixture('bank/connectips/validate_success.json'))]);

    expect(connectIps()->status('ORDER-1', ['amount' => 10000])->status)->toBe(PaymentStatus::Completed);
});

it('throws GatewayException on a non-JSON or HTTP error response without a status', function () {
    Http::fake([CIPS_VALIDATE => Http::response('<html>Unauthorized</html>', 401)]);

    expect(fn () => connectIps()->verify('ORDER-1', Money::rupees(100)))->toThrow(GatewayException::class);
});

it('transactionDetail calls gettxndetail with the same signed body', function () {
    Http::fake([CIPS_DETAIL => Http::response(jsonFixture('bank/connectips/txn_detail.json'))]);

    $detail = connectIps()->transactionDetail('ORDER-1', 10000);

    expect($detail['debitBankCode'])->toBe('2501')
        ->and($detail['chargeAmt'])->toBe('200.00')
        ->and($detail['creditStatus'])->toBe('000');
    Http::assertSent(fn (Request $r) => $r->url() === CIPS_DETAIL
        && $r['referenceId'] === 'ORDER-1'
        && $r['txnAmt'] === 10000
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('MER-123-APP-1:s3cret'))
        && publicVerifier()->verifyBase64(ConnectIpsDriver::validationMessage('123', 'MER-123-APP-1', 'ORDER-1', 10000), $r['token']));
});

it('does not expose the signer or credentials through var_dump', function () {
    ob_start();
    var_dump(connectIps());
    $dump = ob_get_clean();

    expect($dump)->not->toContain('s3cret')->not->toContain('test1234')->not->toContain('RsaSigner');
});
