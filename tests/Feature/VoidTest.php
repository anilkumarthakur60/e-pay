<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\RefundStatus;
use Anil\EPay\Events\RefundFailed;
use Anil\EPay\Events\RefundProcessed;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\UnsupportedOperationException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** A paid card payment, and a bank that gives this answer to a void. */
function paidByCard(string $reference, mixed $voidAnswer = null, PaymentStatus $status = PaymentStatus::Completed, string $search = 'tss_search_voided'): void
{
    test()->configureDriver('nicasia', [
        'mode' => 'sandbox', 'access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 's',
        'merchant_id' => 'M', 'rest_key_id' => 'k', 'rest_shared_secret' => base64_encode('x'),
    ]);
    Transaction::create([
        'reference' => $reference, 'driver' => 'nicasia', 'provider' => 'cybersource', 'mode' => 'sandbox',
        'status' => $status, 'amount' => 10000, 'currency' => 'NPR', 'provider_reference' => 'T1',
    ]);
    Http::fake([
        '*/voids' => $voidAnswer ?? Http::response(['id' => 'V1', 'status' => 'VOIDED'], 201),
        '*/refunds' => Http::response(['id' => 'R1', 'status' => 'PENDING'], 201),
        '*/searches' => Http::response(jsonFixture("card/cybersource/{$search}.json")),
    ]);
    Event::fake([RefundProcessed::class, RefundFailed::class]);
}

it('voids a payment and records the money as returned', function () {
    paidByCard('ORDER-1');

    expect(EPay::void('ORDER-1', 'Wrong item')->success)->toBeTrue();

    $payment = Transaction::sole();
    expect($payment->status)->toBe(PaymentStatus::Refunded)->and($payment->refunded_amount)->toBe(10000)
        ->and($payment->refunds()->sole()->only(['amount', 'status', 'reason', 'provider_reference']))
        ->toBe(['amount' => 10000, 'status' => RefundStatus::Completed, 'reason' => 'Wrong item', 'provider_reference' => 'V1'])
        ->and(DB::table('epay_status_history')->sole()->source)->toBe('void');
    Event::assertDispatchedTimes(RefundProcessed::class, 1);
    expect(fn () => EPay::void('ORDER-1'))->toThrow(EPayException::class);
});

it('leaves a payment refundable when it is too late to void it', function () {
    paidByCard('ORDER-1', Http::response(['id' => 'V1', 'status' => 'FAILED'], 201), search: 'tss_search_found');

    expect(EPay::void('ORDER-1')->success)->toBeFalse();
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed)->and(Refund::sole()->status)->toBe(RefundStatus::Failed);
    Event::assertDispatchedTimes(RefundFailed::class, 1);

    expect(EPay::refund('ORDER-1')->success)->toBeTrue()->and(Transaction::sole()->status)->toBe(PaymentStatus::Refunded);
});

it('blocks further refunds when the outcome of a void is unknown', function (Closure $answer, string $exception) {
    paidByCard('ORDER-1', $answer);

    expect(fn () => EPay::void('ORDER-1'))->toThrow($exception);

    expect(Refund::sole()->status)->toBe(RefundStatus::Unknown);
    expect(fn () => EPay::refund('ORDER-1'))->toThrow(EPayException::class, 'unknown outcome');
})->with([
    'timeout' => [fn () => fn () => throw new ConnectionException('timed out'), ConnectionException::class],
    'unknown answer' => [fn () => fn () => Http::response(['id' => 'V1'], 201), GatewayException::class],
]);

it('refuses to void what cannot be voided', function () {
    paidByCard('ORDER-1');
    EPay::refund('ORDER-1', Money::rupees(10));
    expect(fn () => EPay::void('ORDER-1'))->toThrow(EPayException::class, 'partly refunded');

    $this->configureDriver('khalti', ['secret_key' => 'k']);
    Transaction::create(['reference' => 'K-1', 'driver' => 'khalti', 'provider' => 'khalti', 'mode' => 'sandbox', 'status' => 'completed', 'amount' => 10000, 'currency' => 'NPR']);
    expect(EPay::driver('khalti')->supports(Capability::Void))->toBeFalse();
    expect(fn () => EPay::void('K-1'))->toThrow(UnsupportedOperationException::class);

    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/voids'));
});

it('finds a void made in the bank\'s own dashboard', function () {
    paidByCard('ORDER-1');

    $this->artisan('epay:status', ['reference' => 'ORDER-1'])->assertSuccessful();

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Refunded)->and(Transaction::sole()->refunded_amount)->toBe(10000);
    Event::assertDispatchedTimes(RefundProcessed::class, 1);
});

it('does not take a voided refund for a voided payment', function () {
    paidByCard('ORDER-1');
    $search = jsonFixture('card/cybersource/tss_search_voided.json');
    $credit = $search['_embedded']['transactionSummaries'][0];
    $credit['applicationInformation']['applications'][0]['name'] = 'ics_credit';
    array_splice($search['_embedded']['transactionSummaries'], 1, 0, [$credit]);
    Http::swap(new Factory);
    Http::fake(['*/searches' => Http::response($search)]);

    $this->artisan('epay:status', ['reference' => 'ORDER-1'])->assertSuccessful();

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed)->and(Refund::count())->toBe(0);
});

it('treats a voided payment that was never completed here as cancelled', function () {
    paidByCard('ORDER-1', status: PaymentStatus::Pending);

    EPay::confirm('ORDER-1');

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Cancelled)->and(Refund::count())->toBe(0);
});

it('voids from the command line', function () {
    paidByCard('ORDER-1');

    $this->artisan('epay:refund', ['reference' => 'ORDER-1', '--void' => true])
        ->expectsConfirmation('Void the whole payment [ORDER-1]?', 'yes')->assertSuccessful();
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Refunded);

    $this->artisan('epay:refund', ['reference' => 'ORDER-1', '--void' => true, '--amount' => '10'])->assertFailed();
});

it('voids with the fake driver', function () {
    EPay::fake();
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'FAKE-1'), 'nicasia');
    EPay::settleLate('FAKE-1');

    EPay::void('FAKE-1');

    EPay::assertRefunded('FAKE-1', Money::rupees(100));
});
