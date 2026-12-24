<?php

use Anil\EPay\Drivers\Card\HimalayanBankDriver;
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
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Signers\JoseCodec;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

const HBL_API = 'https://core.demo-paco.2c2p.com/api/1.0/';

function hblPem(string $file): string
{
    return (string) file_get_contents(__DIR__.'/../../../Fixtures/certs/'.$file);
}

function hbl(array $overrides = []): HimalayanBankDriver
{
    test()->configureDriver('hbl', $overrides + [
        'mode' => 'sandbox', 'office_id' => 'DEMOOFFICE', 'api_key' => 'hbl-api-key-1', 'encryption_key_id' => 'kid-1',
        'merchant_signing_key' => hblPem('test.key.pem'), 'merchant_decryption_key' => hblPem('test.key.pem'),
        'paco_encryption_key' => hblPem('test.pub.pem'), 'paco_signing_key' => hblPem('test.pub.pem'),
    ]);

    return app(EPayManager::class)->driver('hbl');
}

/** The tests use one key pair for both sides, so this both reads our requests and writes the bank's answers. */
function hblCodec(): JoseCodec
{
    return new JoseCodec(hblPem('test.key.pem'), hblPem('test.key.pem'), hblPem('test.pub.pem'), hblPem('test.pub.pem'), 'kid-1');
}

function hblToken(array $response, array $claims = []): string
{
    return hblCodec()->encode($claims + ['response' => $response, 'iss' => 'PacoIssuer', 'aud' => 'hbl-api-key-1', 'nbf' => time(), 'exp' => time() + 3600]);
}

function hblAnswer(array $response, int $http = 200, array $claims = []): mixed
{
    return Http::response(hblToken($response, $claims), $http, ['Content-Type' => 'application/jose']);
}

function hblPayment(string $status, array $overrides = []): array
{
    return $overrides + [
        'OrderNo' => 'HBL-1', 'OfficeId' => 'DEMOOFFICE', 'ControllerInternalID' => 'c-1', 'ApprovalCode' => '123456',
        'TransactionAmount' => ['AmountText' => '000000010000', 'CurrencyCode' => 'NPR', 'DecimalPlaces' => 2, 'Amount' => 100.0],
        'PaymentStatusInfo' => ['PaymentStatus' => $status, 'PaymentStep' => 'PA'],
    ];
}

function hblList(array ...$payments): array
{
    return ['ApiResponse' => ['ResponseCode' => 'PC-B050000', 'ResponseDescription' => 'Success'], 'Data' => $payments];
}

function hblSent(Request $request): array
{
    return hblCodec()->decode($request->body());
}

it('resolves with the bank named and stays unconfirmed', function () {
    expect(hbl()->name())->toBe(Provider::HimalayanBank)
        ->and(hbl()->metadata())->toMatchArray(['key' => 'hbl', 'label' => 'Card (Himalayan Bank)', 'channel' => 'card', 'verified' => false]);
    expect(fn () => hbl(['mode' => 'live']))->toThrow(ConfigurationException::class, 'Unverified driver');
    expect(fn () => hbl(['office_id' => null]))->toThrow(ConfigurationException::class, 'office_id');
});

it('opens a payment page with a signed and encrypted request', function () {
    Http::fake(['*' => hblAnswer(['ApiResponse' => ['ResponseCode' => 'PC-B050001'], 'Data' => ['PaymentPage' => ['PaymentPageURL' => 'https://pay.test/p/1']]])]);

    $redirect = hbl()->initiate(new PaymentRequest(Money::rupees('1234.50', 'USD'), 'HBL-1', str_repeat('नेपाल ', 20)));

    expect($redirect->method)->toBe('GET')->and($redirect->url)->toBe('https://pay.test/p/1')->and($redirect->reference)->toBe('HBL-1');
    Http::assertSent(function (Request $request) {
        $sent = hblSent($request);
        $body = $sent['request'];
        expect($request->url())->toBe(HBL_API.'Payment/prePaymentUI')
            ->and($request->header('CompanyApiKey'))->toBe(['hbl-api-key-1'])
            ->and($request->header('Accept'))->toBe(['application/jose'])
            ->and($request->header('Content-Type')[0])->toStartWith('application/jose')
            ->and($sent)->toMatchArray(['iss' => 'hbl-api-key-1', 'aud' => 'PacoAudience', 'CompanyApiKey' => 'hbl-api-key-1'])
            ->and($sent['exp'] - $sent['iat'])->toBe(3600)
            ->and($body)->toMatchArray(['officeId' => 'DEMOOFFICE', 'orderNo' => 'HBL-1', 'paymentType' => 'CC', 'paymentCategory' => 'ECOM', 'request3dsFlag' => 'Y'])
            ->and($body['transactionAmount'])->toBe(['amountText' => '000000123450', 'currencyCode' => 'USD', 'decimalPlaces' => 2, 'amount' => 1234.5])
            ->and(mb_strlen($body['productDescription']))->toBeLessThanOrEqual(50)
            ->and($body['notificationURLs'])->toBe([
                'confirmationURL' => 'https://shop.test/epay/callback/hbl', 'failedURL' => 'https://shop.test/epay/cancel/hbl',
                'cancellationURL' => 'https://shop.test/epay/cancel/hbl', 'backendURL' => 'https://shop.test/epay/webhook/hbl',
            ])
            ->and($body['apiRequest']['requestMessageID'])->toMatch('/^[0-9a-f-]{36}$/')
            ->and($body['apiRequest']['requestDateTime'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/');

        return true;
    });
});

it('reports why the bank refused to open a page', function () {
    Http::fake(['*' => hblAnswer(['ApiResponse' => ['ResponseCode' => 'PC-B050410', 'ResponseDescription' => 'Invalid office profile']], 400)]);

    try {
        hbl()->initiate(new PaymentRequest(Money::rupees(100), 'HBL-1'));
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('Invalid office profile')->and($e->providerCode)->toBe('PC-B050410')->and($e->httpStatus)->toBe(400);
    }
});

it('refuses an order number the bank would reject', function () {
    hbl();
    expect(fn () => EPay::checkout(new PaymentRequest(Money::rupees(100), str_repeat('A', 41)), 'hbl'))->toThrow(InvalidArgumentException::class);
});

it('reads the payment status', function (string $native, PaymentStatus $expected) {
    Http::fake(['*' => hblAnswer(hblList(hblPayment($native)))]);

    $result = hbl()->verify('HBL-1', Money::rupees(100));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue()->and($result->providerReference)->toBe('c-1');
    Http::assertSent(fn (Request $request) => $request->url() === HBL_API.'Inquiry/transactionList'
        && hblSent($request)['request']['advSearchParams']['orderNo'] === ['HBL-1']
        && hblSent($request)['request']['advSearchParams']['officeId'] === ['DEMOOFFICE']);
})->with([
    'authorised' => ['A', PaymentStatus::Completed], 'settled' => ['S', PaymentStatus::Completed], 'pending' => ['P', PaymentStatus::Pending],
    'failed' => ['F', PaymentStatus::Failed], 'voided' => ['V', PaymentStatus::Cancelled], 'a letter nobody documents' => ['Q', PaymentStatus::Ambiguous],
]);

it('reads amounts from the camel case names in the documentation too', function () {
    Http::fake(['*' => hblAnswer(['apiResponse' => ['responseCode' => 'PC-B050000'], 'data' => [[
        'orderNo' => 'HBL-1', 'officeID' => 'DEMOOFFICE', 'paymentStatusInfo' => ['paymentStatus' => 'S', 'paymentStep' => 'ST'],
        'transactionAmount' => ['amountText' => '000000010000', 'currencyCode' => 'NPR', 'decimalPlaces' => 2],
    ]]])]);

    expect(hbl()->verify('HBL-1', Money::rupees(100))->amount?->paisa)->toBe(10000);
});

it('refuses a different amount or currency', function (string $amountText, string $currency) {
    Http::fake(['*' => hblAnswer(hblList(hblPayment('S', ['TransactionAmount' => ['AmountText' => $amountText, 'CurrencyCode' => $currency, 'DecimalPlaces' => 2]])))]);

    hbl()->verify('HBL-1', Money::rupees(100));
})->with([['000000000100', 'NPR'], ['000000010000', 'USD']])->throws(AmountMismatchException::class);

it('takes the paid attempt when the card was tried more than once', function () {
    Http::fake(['*' => hblAnswer(hblList(hblPayment('F'), hblPayment('S'), hblPayment('F')))]);

    expect(hbl()->verify('HBL-1', Money::rupees(100))->status)->toBe(PaymentStatus::Completed);
});

it('ignores a payment that belongs to another order or office', function (array $other) {
    Http::fake(['*' => hblAnswer(hblList(hblPayment('S', $other)))]);

    expect(hbl()->verify('HBL-1', Money::rupees(100))->status)->toBe(PaymentStatus::NotFound);
})->with([[['OrderNo' => 'HBL-2']], [['OfficeId' => 'OTHER']]]);

it('says not found when the bank has no such order', function (mixed $answer) {
    Http::fake(['*' => $answer()]);

    expect(hbl()->verify('HBL-1', Money::rupees(100))->status)->toBe(PaymentStatus::NotFound);
})->with([
    'empty list' => fn () => fn () => hblAnswer(hblList()),
    'not found code' => fn () => fn () => hblAnswer(['ApiResponse' => ['ResponseCode' => 'PC-B052305', 'ResponseDescription' => 'Transaction not found']], 400),
]);

it('does not trust an answer that is not from the bank and for this merchant', function (mixed $answer, string $exception) {
    Http::fake(['*' => $answer()]);

    expect(fn () => hbl()->verify('HBL-1', Money::rupees(100)))->toThrow($exception);
})->with([
    'plain JSON' => [fn () => fn () => Http::response(['response' => hblList(hblPayment('S'))]), GatewayException::class],
    'other issuer' => [fn () => fn () => hblAnswer(hblList(hblPayment('S')), claims: ['iss' => 'Someone']), InvalidSignatureException::class],
    'other merchant' => [fn () => fn () => hblAnswer(hblList(hblPayment('S')), claims: ['aud' => 'another-key']), InvalidSignatureException::class],
    'expired' => [fn () => fn () => hblAnswer(hblList(hblPayment('S')), claims: ['exp' => time() - 600]), InvalidSignatureException::class],
    'not valid yet' => [fn () => fn () => hblAnswer(hblList(hblPayment('S')), claims: ['nbf' => time() + 600]), InvalidSignatureException::class],
    'no expiry' => [fn () => fn () => hblAnswer(hblList(hblPayment('S')), claims: ['exp' => null]), InvalidSignatureException::class],
    'no list' => [fn () => fn () => hblAnswer(['ApiResponse' => ['ResponseCode' => 'PC-B050099', 'ResponseDescription' => 'System error']]), GatewayException::class],
]);

it('treats the customer return as a hint', function () {
    $result = hbl()->handleCallback(['orderNo' => 'HBL-1', 'paymentStatus' => 'S']);

    expect($result->status)->toBe(PaymentStatus::Pending)->and($result->verified)->toBeFalse()->and($result->reference)->toBe('HBL-1');
});

it('settles a payment from the bank notification after asking the bank', function () {
    Http::fake([
        '*prePaymentUI' => hblAnswer(['ApiResponse' => ['ResponseCode' => 'PC-B050001'], 'Data' => ['PaymentPage' => ['PaymentPageURL' => 'https://pay.test/p/1']]]),
        '*transactionList' => hblAnswer(hblList(hblPayment('A'))),
    ]);
    hbl();
    EPay::checkout(new PaymentRequest(Money::rupees(100), 'HBL-1'), 'hbl');
    $send = fn (string $body) => $this->call('POST', '/epay/webhook/hbl', server: ['CONTENT_TYPE' => 'application/jose'], content: $body);

    $send('e30.e30.e30.e30.e30')->assertStatus(401);
    $send((string) json_encode(['response' => ['Data' => ['paymentResult' => ['orderNo' => 'HBL-1']]]]))->assertStatus(401);
    expect(Transaction::sole()->status)->not->toBe(PaymentStatus::Completed);

    $notice = hblToken(['ApiResponse' => ['ResponseCode' => 'PC-B050000'], 'Data' => ['paymentResult' => hblPayment('A')]]);
    $send($notice)->assertOk()->assertJson(['status' => 'completed']);
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
});

it('does not take the notification itself as proof', function () {
    $request = HttpRequest::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/jose'], content: hblToken(['Data' => ['paymentResult' => hblPayment('A')]]));

    expect(hbl()->verifyWebhookSignature($request))->toBeTrue()
        ->and(hbl()->handleWebhook($request)->verified)->toBeFalse()
        ->and(hbl()->handleWebhook($request)->reference)->toBe('HBL-1');
});

// ------------------------------------------------------------------ void and refund

it('offers refunds only when a refund user is configured', function () {
    expect(hbl()->supports(Capability::Refund))->toBeFalse()->and(hbl()->supports(Capability::Void))->toBeTrue()
        ->and(hbl(['refund_username' => 'ram'])->supports(Capability::Refund))->toBeTrue();
});

it('voids a payment', function () {
    Http::fake(['*' => hblAnswer(['ApiResponse' => ['ResponseCode' => 'PC-B050000'], 'Data' => hblPayment('V')])]);

    expect(hbl()->void(new RefundRequest('HBL-1'))->success)->toBeTrue();
    Http::assertSent(fn (Request $request) => $request->url() === HBL_API.'Void' && hblSent($request)['request']['orderNo'] === 'HBL-1');
});

it('refunds the asked amount', function () {
    Http::fake([
        '*transactionList' => hblAnswer(hblList(hblPayment('S'))),
        '*refund' => hblAnswer(['ApiResponse' => ['ResponseCode' => 'PC-B050000'], 'Data' => ['RefundNo' => 'HBL-1-R01'] + hblPayment('S')]),
    ]);

    $result = hbl(['refund_username' => 'ram'])->refund(new RefundRequest('HBL-1', amount: Money::rupees(40)));

    expect($result->success)->toBeTrue()->and($result->refundReference)->toBe('HBL-1-R01')->and($result->amount?->paisa)->toBe(4000);
    Http::assertSent(fn (Request $request) => $request->url() === HBL_API.'Refund/refund'
        && hblSent($request)['request']['refundAmount'] === ['amountText' => '000000004000', 'currencyCode' => 'NPR', 'decimalPlaces' => 2, 'amount' => 40]
        && hblSent($request)['request']['localMakerChecker'] === ['maker' => ['username' => 'ram']]);
});

it('refunds the whole payment when no amount is given', function () {
    Http::fake([
        '*transactionList' => hblAnswer(hblList(hblPayment('S'))),
        '*refund' => hblAnswer(['Data' => ['RefundNo' => 'HBL-1-R01'] + hblPayment('S')]),
    ]);

    expect(hbl(['refund_username' => 'ram'])->refund(new RefundRequest('HBL-1'))->amount?->paisa)->toBe(10000);
});

it('leaves a refund open unless the bank clearly answered', function (int $http, array $data, ?int $expected) {
    Http::fake(['*transactionList' => hblAnswer(hblList(hblPayment('S'))), '*' => hblAnswer(['ApiResponse' => ['ResponseCode' => 'X'], 'Data' => $data], $http)]);

    try {
        hbl(['refund_username' => 'ram'])->refund(new RefundRequest('HBL-1', amount: Money::rupees(40)));
        $this->fail('expected GatewayException');
    } catch (GatewayException $e) {
        expect($e->httpStatus)->toBe($expected);
    }
})->with([
    'waiting for approval in the bank portal' => [202, ['RefundNo' => 'HBL-1-R01'], 202],
    'no refund number' => [200, [], 200],
    'failed reason' => [200, ['RefundNo' => 'HBL-1-R01', 'FailedReason' => 'Declined'], 200],
    'rejected' => [400, [], 400],
]);

it('leaves a void open unless the payment is now voided', function () {
    Http::fake(['*' => hblAnswer(['ApiResponse' => ['ResponseCode' => 'X'], 'Data' => hblPayment('A')])]);

    expect(fn () => hbl()->void(new RefundRequest('HBL-1')))->toThrow(GatewayException::class);
});

it('records a void made in the bank portal', function () {
    Http::fake(['*' => hblAnswer(hblList(hblPayment('V')))]);
    hbl();
    Transaction::create(['reference' => 'HBL-1', 'driver' => 'hbl', 'provider' => 'hbl', 'mode' => 'sandbox', 'status' => PaymentStatus::Completed, 'amount' => 10000, 'currency' => 'NPR']);

    EPay::confirm('HBL-1', context: ['force_refresh' => true]);

    expect(Transaction::sole())->status->toBe(PaymentStatus::Refunded)->refunded_amount->toBe(10000);
});
