<?php

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Events\PaymentCancelled;
use Anil\EPay\Events\PaymentInitiated;
use Anil\EPay\Events\PaymentPending;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Events\PaymentUnresolved;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\ReferenceAlreadyUsedException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

it('checkout records an initiated transaction and fires the event', function () {
    Event::fake();
    $redirect = EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-1'), 'fake');

    expect($redirect->reference)->toBe('CO-1');
    $tx = Transaction::reference('CO-1')->firstOrFail();
    expect($tx->status)->toBe(PaymentStatus::Initiated)
        ->and($tx->driver)->toBe('fake')
        ->and($tx->provider_reference)->toBe('FAKE-CO-1')
        ->and($tx->amount)->toBe(1000);
    Event::assertDispatched(PaymentInitiated::class);
});

it('rejects a reused reference without resetting or overwriting a paid transaction', function () {
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-REUSED'), 'fake');
    FakeDriver::settle('CO-REUSED', PaymentStatus::Completed);
    EPay::confirm('CO-REUSED');

    $before = Transaction::reference('CO-REUSED')->firstOrFail();
    $providerReference = $before->provider_reference;

    expect(fn () => EPay::checkout(
        PaymentRequest::make(Money::rupees(20), 'CO-REUSED'),
        'fake'
    ))->toThrow(ReferenceAlreadyUsedException::class, 'has already been used');

    $after = Transaction::reference('CO-REUSED')->firstOrFail();
    expect($after->status)->toBe(PaymentStatus::Completed)
        ->and($after->amount)->toBe(1000)
        ->and($after->provider_reference)->toBe($providerReference);
});

it('confirm verifies with the stored amount and fires success once', function () {
    Event::fake([PaymentSucceeded::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-2'), 'fake');
    FakeDriver::settle('CO-2', PaymentStatus::Completed);

    $r1 = EPay::confirm('CO-2');
    $r2 = EPay::confirm('CO-2');

    expect($r1->isVerifiedSuccess())->toBeTrue()->and($r2->isVerifiedSuccess())->toBeTrue();
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    expect(Transaction::reference('CO-2')->first()->paid_at)->not->toBeNull();
});

it('does not move a completed transaction backwards', function () {
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-3'), 'fake');
    FakeDriver::settle('CO-3', PaymentStatus::Completed);
    EPay::confirm('CO-3');

    FakeDriver::settle('CO-3', PaymentStatus::Pending);
    EPay::confirm('CO-3');

    expect(Transaction::reference('CO-3')->first()->status)->toBe(PaymentStatus::Completed);
});

it('schedules a recheck for pending results', function () {
    Queue::fake();
    Event::fake([PaymentPending::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-4'), 'fake');
    FakeDriver::settle('CO-4', PaymentStatus::Pending);

    EPay::confirm('CO-4');

    Queue::assertPushed(RecheckPendingPayment::class, fn ($job) => $job->reference === 'CO-4');
    Event::assertDispatched(PaymentPending::class);
    expect(Transaction::reference('CO-4')->first()->next_recheck_at)->not->toBeNull();
});

it('recheck job completes a payment that settled later', function () {
    Event::fake([PaymentSucceeded::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-5'), 'fake');
    FakeDriver::settle('CO-5', PaymentStatus::Completed);

    (new RecheckPendingPayment('CO-5'))->handle(app(EPayManager::class), EPay::recorder());

    expect(Transaction::reference('CO-5')->first()->status)->toBe(PaymentStatus::Completed);
    Event::assertDispatched(PaymentSucceeded::class);
});

it('recheck job leaves payment ambiguous after attempts are exhausted', function () {
    Event::fake([PaymentUnresolved::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-6'), 'fake');
    $tx = Transaction::reference('CO-6')->first();
    $tx->attempts = 7;
    $tx->save();

    (new RecheckPendingPayment('CO-6'))->handle(app(EPayManager::class), EPay::recorder());

    expect($tx->fresh()->status)->toBe(PaymentStatus::Ambiguous)
        ->and($tx->fresh()->verified_at)->toBeNull();
    Event::assertDispatched(PaymentUnresolved::class);
});

it('cancel route leaves an unverified payment pending', function () {
    Event::fake([PaymentCancelled::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-7'), 'fake');

    $this->get('/epay/cancel/fake?reference=CO-7')->assertRedirectContains('https://shop.test/failed');

    expect(Transaction::reference('CO-7')->first()->status->needsRecheck())->toBeTrue();
});

it('callback with a bad signature rejects without changing the transaction', function () {
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-8'), 'fake');

    $this->get('/epay/callback/fake?reference=CO-8&status=completed&signature=bad')
        ->assertRedirectContains('status=rejected');

    expect(Transaction::reference('CO-8')->first()->status)->toBe(PaymentStatus::Initiated);
});

it('works with persistence disabled', function () {
    config()->set('epay.persistence.enabled', false);
    app()->forgetInstance(EPayManager::class);
    Event::fake([PaymentSucceeded::class]);

    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-9'), 'fake');
    FakeDriver::settle('CO-9', PaymentStatus::Completed);
    $r = EPay::confirm('CO-9', 'fake');

    expect($r->isVerifiedSuccess())->toBeTrue()
        ->and(Transaction::count())->toBe(0);
    Event::assertDispatched(PaymentSucceeded::class);
});

it('records full and partial refunds without exceeding the paid amount', function () {
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-REFUND'), 'fake');
    FakeDriver::settle('CO-REFUND', PaymentStatus::Completed);
    EPay::confirm('CO-REFUND');

    $partial = EPay::refund('CO-REFUND', Money::rupees(4), 'customer request');
    expect($partial->success)->toBeTrue();
    $tx = Transaction::reference('CO-REFUND')->firstOrFail();
    expect($tx->status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and($tx->refunded_amount)->toBe(400);

    $full = EPay::refund('CO-REFUND', Money::rupees(6), 'balance refund');
    expect($full->success)->toBeTrue();
    $tx = Transaction::reference('CO-REFUND')->firstOrFail();
    expect($tx->status)->toBe(PaymentStatus::Refunded)
        ->and($tx->refunded_amount)->toBe(1000);
    expect(Refund::where('transaction_id', $tx->id)->count())->toBe(2);

    expect(fn () => EPay::refund('CO-REFUND', Money::rupees(1)))
        ->toThrow(EPayException::class);
});

it('fires one success event when simultaneous results repeat a completed payment', function () {
    Event::fake([PaymentSucceeded::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-CONCURRENT'), 'fake');

    $result = new PaymentResult(
        PaymentStatus::Completed,
        Provider::Fake,
        'CO-CONCURRENT',
        'FAKE-CO-CONCURRENT',
        Money::rupees(10),
        raw: ['source' => 'test'],
        verified: true,
    );

    EPay::recorder()->recordResult($result, 'fake', 'callback');
    EPay::recorder()->recordResult($result, 'fake', 'webhook');
    EPay::recorder()->recordResult($result, 'fake', 'recheck');

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('exposes a safe QR status endpoint for a stored payment', function () {
    EPay::checkout(PaymentRequest::make(Money::rupees(12), 'CO-QR'), 'fake');

    $this->get('/epay/qr/status/CO-QR')
        ->assertOk()
        ->assertJsonStructure(['status']);
});

it('EPay::fake routes every driver to the fake', function () {
    EPay::fake();
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-10'), 'esewa');
    EPay::assertInitiated('CO-10', fn ($req) => $req->amount->paisa === 1000);
});
