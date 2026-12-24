<?php

use Anil\EPay\Drivers\Wallet\HamroPayDriver;
use Anil\EPay\DTO\LineItem;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Transaction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const HAMRO_API = 'https://uat-payclient.hamropatro.com/v1/checkout/';

function hamro(array $overrides = []): HamroPayDriver
{
    test()->configureDriver('hamropay', $overrides + [
        'mode' => 'sandbox', 'merchant_id' => 'HP-M', 'client_id' => 'HP-C', 'client_api_key' => 'hamro-api-key',
        'secret_key' => 'hamro-secret-1', 'webhook_secret' => 'hamro-webhook-1',
    ]);

    return app(EPayManager::class)->driver('hamropay');
}

function hamroSign(string $text, string $secret = 'hamro-secret-1'): string
{
    return base64_encode(hash_hmac('sha512', $text, $secret, true));
}

it('resolves and stays unconfirmed', function () {
    expect(hamro()->name())->toBe(Provider::HamroPay)->and(hamro()->metadata()['verified'])->toBeFalse();
    expect(fn () => hamro(['mode' => 'live']))->toThrow(ConfigurationException::class, 'Unverified driver');
    expect(fn () => hamro(['client_id' => null]))->toThrow(ConfigurationException::class, 'client_id');
});

it('opens a session and posts the customer to the checkout page', function () {
    Http::fake(['*' => Http::response(['sessionId' => 'S-1'])]);

    $redirect = hamro()->initiate(new PaymentRequest(Money::rupees('110.50'), 'HP-1', 'Tea', items: [new LineItem('T', 'Tea', Money::rupees('55.25'), 2)]));

    expect($redirect->method)->toBe('POST')->and($redirect->url)->toBe('https://uat-checkout-pay.hamropatro.com/api/checkout')
        ->and($redirect->fields)->toBe([
            'merchant_id' => 'HP-M', 'session_id' => 'S-1', 'token' => hamroSign('HP-M,HP-1,S-1,11050,HP-C,hamro-api-key'),
            'merchant_transaction_id' => 'HP-1', 'remarks' => 'Tea',
        ]);
    Http::assertSent(fn (Request $r) => $r->url() === HAMRO_API.'sessionId'
        && $r->header('Client-Id') === ['HP-C'] && $r->header('Client-API-Key') === ['hamro-api-key']
        && $r->header('Signature') === [hamroSign('HP-1,11050,HP-M,HP-C,hamro-api-key')]
        && $r['merchantTxnId'] === 'HP-1' && $r['transactionAmount'] === 11050 && $r['merchantId'] === 'HP-M'
        && $r['successRedirectionUrl'] === 'https://shop.test/epay/callback/hamropay?reference=HP-1'
        && $r['failedRedirectionUrl'] === 'https://shop.test/epay/cancel/hamropay?reference=HP-1'
        && $r['productList'] === [['name' => 'Tea', 'price' => 5525, 'quantity' => 2]]);
});

it('reports why a session was refused', function () {
    Http::fake(['*' => Http::response(['code' => 16, 'message' => 'Invalid signature'], 401)]);

    expect(fn () => hamro()->initiate(new PaymentRequest(Money::rupees(100), 'HP-1')))->toThrow(GatewayException::class, 'Invalid signature');
});

it('keeps to the published limits', function (int $rupees) {
    hamro();
    EPay::checkout(new PaymentRequest(Money::rupees($rupees), 'HP-1'), 'hamropay');
})->with([9, 50001])->throws(InvalidArgumentException::class);

it('reads the payment status', function (string $native, PaymentStatus $expected) {
    Http::fake(['*' => Http::response(['merchantTxnId' => 'HP-1', 'status' => $native, 'amount' => 10000, 'transactionId' => 'W-1'])]);

    $result = hamro()->verify('HP-1', Money::rupees(100));

    expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
    Http::assertSent(fn (Request $r) => $r->url() === HAMRO_API.'transaction' && $r->data() === ['merchantId' => 'HP-M', 'merchantTxnId' => 'HP-1']
        && $r->header('Signature') === [hamroSign('HP-1,HP-M,HP-C,hamro-api-key')]);
})->with([
    ['SUCCESS', PaymentStatus::Completed], ['COMPLETED', PaymentStatus::Completed], ['PENDING', PaymentStatus::Pending],
    ['NOT_INITIATED', PaymentStatus::Pending], ['FAILED', PaymentStatus::Failed], ['ODD', PaymentStatus::Ambiguous],
]);

it('refuses a different amount', function () {
    Http::fake(['*' => Http::response(['merchantTxnId' => 'HP-1', 'status' => 'SUCCESS', 'amount' => 100])]);

    hamro()->verify('HP-1', Money::rupees(100));
})->throws(AmountMismatchException::class);

it('does not complete a payment whose amount is missing or belongs to another payment', function (array $answer, string $error) {
    Http::fake(['*' => Http::response($answer)]);

    expect(fn () => hamro()->verify('HP-1', Money::rupees(100)))->toThrow($error);
})->with([
    'no amount' => [['merchantTxnId' => 'HP-1', 'status' => 'SUCCESS'], AmountMismatchException::class],
    'other payment' => [['merchantTxnId' => 'HP-2', 'status' => 'SUCCESS', 'amount' => 10000], GatewayException::class],
    'no status' => [['message' => 'down'], GatewayException::class],
]);

it('settles from a signed notification only, after asking Hamro Pay', function () {
    Http::fake([
        '*sessionId' => Http::response(['sessionId' => 'S-1']),
        '*transaction' => Http::response(['merchantTxnId' => 'HP-1', 'status' => 'SUCCESS', 'amount' => 10000]),
    ]);
    hamro();
    EPay::checkout(new PaymentRequest(Money::rupees(100), 'HP-1'), 'hamropay');
    $notice = ['merchantTxnId' => 'HP-1', 'status' => 'SUCCESS', 'amount' => 10000];

    $this->postJson('/epay/webhook/hamropay', $notice)->assertStatus(401);
    $this->postJson('/epay/webhook/hamropay', $notice, ['Signature' => hamroSign('HP-1,HP-M,SUCCESS,10000')])->assertStatus(401);
    expect(Transaction::sole()->status)->not->toBe(PaymentStatus::Completed);

    $this->postJson('/epay/webhook/hamropay', $notice, ['Signature' => hamroSign('HP-1,HP-M,SUCCESS,10000', 'hamro-webhook-1')])->assertOk();
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
});

it('offers no webhook without its secret', function () {
    hamro(['webhook_secret' => null]);

    $this->postJson('/epay/webhook/hamropay', ['merchantTxnId' => 'HP-1'], ['Signature' => hamroSign('HP-1,HP-M,,', '')])->assertStatus(404);
});

it('names the missing live checkout address', function () {
    Http::fake(['*' => Http::response(['sessionId' => 'S-1'])]);
    $live = ['mode' => 'live', 'allow_live' => true];

    expect(fn () => hamro($live)->initiate(new PaymentRequest(Money::rupees(100), 'HP-1')))->toThrow(ConfigurationException::class, 'HAMROPAY_GATEWAY_URL');
    expect(hamro($live + ['endpoint_override' => ['gateway' => 'https://live.test/api/checkout']])->initiate(new PaymentRequest(Money::rupees(100), 'HP-1'))->url)->toBe('https://live.test/api/checkout');
});
