<?php

use Anil\EPay\Drivers\Card\NabilBankDriver;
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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const NABIL_API = 'https://stagesys.nabilbank.com/api/EPayment/';

function nabil(array $overrides = []): NabilBankDriver
{
    test()->configureDriver('nabil', $overrides + ['mode' => 'sandbox', 'merchant_id' => 'NABILMERCHANT', 'password' => 'nabil-password-1']);

    return app(EPayManager::class)->driver('nabil');
}

function nabilStatus(array $data = [], string $status = '00', string $message = 'Success'): array
{
    return ['status' => $status, 'message' => $message, 'data' => $data + ['invoiceNo' => 'NB-1', 'transactionId' => 'T-1']];
}

function nabilAnswers(mixed $status): void
{
    Http::fake([
        '*Initiate' => Http::response(['status' => '00', 'data' => ['redirectionUrl' => 'https://pay.nabil.test/1']]),
        '*CheckStatus' => $status,
    ]);
}

it('resolves with the bank named and stays unconfirmed', function () {
    expect(nabil()->name())->toBe(Provider::NabilBank)
        ->and(nabil()->metadata())->toMatchArray(['key' => 'nabil', 'label' => 'Card (Nabil Bank)', 'channel' => 'card', 'verified' => false]);
    expect(fn () => nabil(['mode' => 'live']))->toThrow(ConfigurationException::class, 'Unverified driver');
    expect(fn () => nabil(['password' => '']))->toThrow(ConfigurationException::class, 'password');
});

it('opens the bank page', function () {
    nabilAnswers(null);

    $redirect = nabil()->initiate(new PaymentRequest(Money::rupees(100), 'NB-1', 'Two shirts', items: [new LineItem('S', 'Shirt', Money::rupees(50), 2)]));

    expect($redirect->method)->toBe('GET')->and($redirect->url)->toBe('https://pay.nabil.test/1');
    Http::assertSent(fn (Request $r) => $r->url() === NABIL_API.'Initiate' && $r->data() === [
        'totalAmount' => '100.00', 'merchantId' => 'NABILMERCHANT', 'invoiceNo' => 'NB-1', 'returnUrl' => 'https://shop.test/epay/callback/nabil',
        'remarks' => 'Two shirts', 'password' => 'nabil-password-1',
        'productDetails' => [['productName' => 'Shirt', 'quantity' => 2, 'rate' => '50.00', 'total' => '100.00']],
    ]);
});

it('reports why the bank refused to open a page', function () {
    Http::fake(['*' => Http::response(['status' => '01', 'message' => 'Invalid credentials'])]);

    expect(fn () => nabil()->initiate(new PaymentRequest(Money::rupees(100), 'NB-1')))->toThrow(GatewayException::class, 'Invalid credentials');
});

it('treats the customer return as a hint', function () {
    $result = nabil()->handleCallback(['status' => '00', 'message' => 'Success', 'transactionId' => 'T-1', 'invoiceNo' => 'NB-1']);

    expect($result->status)->toBe(PaymentStatus::Pending)->and($result->verified)->toBeFalse()->and($result->reference)->toBe('NB-1');
});

it('completes a payment and says that the bank reported no amount', function () {
    nabilAnswers(Http::response(nabilStatus()));

    $result = nabil()->verify('NB-1', Money::rupees(100), ['provider_reference' => null, 'callback' => ['transactionId' => 'T-1']]);

    expect($result->status)->toBe(PaymentStatus::Completed)->and($result->verified)->toBeTrue()
        ->and($result->amount)->toBeNull()->and($result->meta)->toBe(['amount_unverified' => true])->and($result->providerReference)->toBe('T-1');
    Http::assertSent(fn (Request $r) => $r->url() === NABIL_API.'CheckStatus'
        && $r->data() === ['merchantId' => 'NABILMERCHANT', 'invoiceNo' => 'NB-1', 'transactionId' => 'T-1', 'password' => 'nabil-password-1']);
});

it('compares the amount when the bank does report one', function () {
    nabilAnswers(Http::response(nabilStatus(['amount' => '1.00'])));

    nabil()->verify('NB-1', Money::rupees(100), ['callback' => ['transactionId' => 'T-1']]);
})->throws(AmountMismatchException::class);

it('refuses the transaction of another invoice', function (array $data) {
    nabilAnswers(Http::response(['status' => '00', 'message' => 'Success', 'data' => $data]));

    expect(fn () => nabil()->verify('NB-1', Money::rupees(100), ['callback' => ['transactionId' => 'T-9']]))->toThrow(GatewayException::class, 'invoice');
})->with([[['invoiceNo' => 'NB-2', 'transactionId' => 'T-9']], [['transactionId' => 'T-9']], [[]]]);

it('keeps a payment open on any other answer, because the codes are not published', function () {
    nabilAnswers(Http::response(nabilStatus(status: '01', message: 'Not paid')));

    $result = nabil()->verify('NB-1', Money::rupees(100), ['callback' => ['transactionId' => 'T-1']]);

    expect($result->status)->toBe(PaymentStatus::Pending)->and($result->message)->toContain('Not paid');
});

it('cannot ask without the transaction number from the return', function () {
    nabilAnswers(Http::response(nabilStatus()));

    expect(fn () => nabil()->verify('NB-1', Money::rupees(100)))->toThrow(GatewayException::class, 'transaction');
    Http::assertNothingSent();
});

it('remembers the transaction number, so the payment completes after an outage', function () {
    config(['epay.http.retries' => 0]);
    $down = true;
    nabilAnswers(function () use (&$down) {
        return $down ? throw new ConnectionException('down') : Http::response(nabilStatus());
    });
    nabil();
    EPay::checkout(new PaymentRequest(Money::rupees(100), 'NB-1'), 'nabil');
    $this->get('/epay/callback/nabil?status=00&transactionId=T-1&invoiceNo=NB-1');
    expect(Transaction::sole()->status->needsRecheck())->toBeTrue();

    $down = false;
    expect(EPay::confirm('NB-1')->status)->toBe(PaymentStatus::Completed);
});
