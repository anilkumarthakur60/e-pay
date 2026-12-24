<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Signers\CybersourceSigner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Roadmap 3.2.9: card payments in currencies other than NPR.

function dollarCard(array $extra = []): void
{
    test()->configureDriver('nicasia', $extra + [
        'mode' => 'sandbox', 'access_key' => 'dollar-access-key', 'profile_id' => 'P', 'secret_key' => 'dollar-secret-key', 'currencies' => ['NPR', 'USD'],
        'merchant_id' => 'M', 'rest_key_id' => 'dollar-rest-key', 'rest_shared_secret' => base64_encode('dollar-shared-secret'),
    ]);
}

function dollarReturn(array $fields): array
{
    $fields += ['decision' => 'ACCEPT', 'reason_code' => '100', 'req_reference_number' => 'USD-1', 'transaction_id' => '777', 'req_currency' => 'USD', 'req_amount' => '25.00', 'auth_amount' => '25.00'];
    $fields['signed_field_names'] = implode(',', [...array_keys($fields), 'signed_field_names']);

    return $fields + ['signature' => (new CybersourceSigner('dollar-secret-key'))->sign($fields)];
}

it('sends, settles and refunds a dollar payment in dollars', function () {
    dollarCard();
    Http::fake(['*refunds' => Http::response(['id' => 'R-1', 'status' => 'PENDING', 'refundAmountDetails' => ['refundAmount' => '5.00', 'currency' => 'USD']], 201), '*' => Http::response([], 500)]);

    $redirect = EPay::checkout(new PaymentRequest(Money::rupees(25, 'USD'), 'USD-1'), 'nicasia');
    expect($redirect->fields)->toMatchArray(['currency' => 'USD', 'amount' => '25.00']);

    $this->post('/epay/callback/nicasia', dollarReturn([]));
    expect(Transaction::sole())->status->toBe(PaymentStatus::Completed)->currency->toBe('USD')->amount->toBe(2500);

    expect(EPay::refund('USD-1', Money::rupees(5, 'USD'))->success)->toBeTrue();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/refunds') && $r['orderInformation']['amountDetails'] === ['totalAmount' => '5.00', 'currency' => 'USD']);
});

it('does not take 25 rupees for 25 dollars', function () {
    dollarCard();
    Http::fake(['*' => Http::response([], 500)]);
    EPay::checkout(new PaymentRequest(Money::rupees(25, 'USD'), 'USD-1'), 'nicasia');

    $this->post('/epay/callback/nicasia', dollarReturn(['req_currency' => 'NPR']));

    expect(Transaction::sole()->status)->not->toBe(PaymentStatus::Completed);
});

it('refuses to refund in another currency', function () {
    dollarCard();
    EPay::checkout(new PaymentRequest(Money::rupees(25, 'USD'), 'USD-1'), 'nicasia');
    Transaction::sole()->update(['status' => PaymentStatus::Completed, 'provider_reference' => '777']);
    Http::fake();

    expect(fn () => EPay::refund('USD-1', Money::rupees(5)))->toThrow(EPayException::class);
    Http::assertNothingSent();
});

it('offers only the methods that take the currency', function () {
    dollarCard();
    $this->configureDriver('khalti', ['secret_key' => 'khalti-secret-1']);

    expect(array_column(EPay::available(Money::rupees(100, 'USD')), 'key'))->toBe(['nicasia'])
        ->and(array_column(EPay::available(Money::rupees(100)), 'key'))->toContain('nicasia', 'khalti');
});

it('names the currency in limits and on the QR page', function () {
    dollarCard(['min_amount_paisa' => 1000]);
    expect(fn () => EPay::checkout(new PaymentRequest(Money::rupees(9, 'USD'), 'USD-1'), 'nicasia'))->toThrow(InvalidArgumentException::class, 'USD 10');

    EPay::checkout(new PaymentRequest(Money::rupees(25, 'USD'), 'USD-2'), 'nicasia');
    $this->get('/epay/qr/USD-2')->assertSee('USD 25.00')->assertDontSee('NPR');
});

it('reads the amount of the refund command in the currency of the payment', function () {
    dollarCard();
    Http::fake(['*' => Http::response(['id' => 'R-1', 'status' => 'PENDING'], 201)]);
    EPay::checkout(new PaymentRequest(Money::rupees(25, 'USD'), 'USD-1'), 'nicasia');
    Transaction::sole()->update(['status' => PaymentStatus::Completed, 'provider_reference' => '777']);

    $this->artisan('epay:refund USD-1 --amount=5')->expectsConfirmation('Refund USD 5.00 for [USD-1]?', 'yes')->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r['orderInformation']['amountDetails'] === ['totalAmount' => '5.00', 'currency' => 'USD']);
});
