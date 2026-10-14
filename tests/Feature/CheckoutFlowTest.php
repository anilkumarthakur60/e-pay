<?php

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Events\PaymentCancelled;
use Anil\EPay\Events\PaymentFailed;
use Anil\EPay\Events\PaymentInitiated;
use Anil\EPay\Events\PaymentPending;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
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

it('recheck job expires after attempts are exhausted', function () {
    Event::fake([PaymentFailed::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-6'), 'fake');
    $tx = Transaction::reference('CO-6')->first();
    $tx->attempts = 7;
    $tx->save();

    (new RecheckPendingPayment('CO-6'))->handle(app(EPayManager::class), EPay::recorder());

    expect($tx->fresh()->status)->toBe(PaymentStatus::Expired);
    Event::assertDispatched(PaymentFailed::class);
});

it('cancel route marks the transaction cancelled', function () {
    Event::fake([PaymentCancelled::class]);
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-7'), 'fake');

    $this->get('/epay/cancel/fake?reference=CO-7')->assertRedirectContains('https://shop.test/failed');

    expect(Transaction::reference('CO-7')->first()->status)->toBe(PaymentStatus::Cancelled);
    Event::assertDispatched(PaymentCancelled::class);
});

it('callback with a bad signature fails the transaction', function () {
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-8'), 'fake');

    $this->get('/epay/callback/fake?reference=CO-8&status=completed&signature=bad')
        ->assertRedirectContains('status=failed');

    expect(Transaction::reference('CO-8')->first()->status)->toBe(PaymentStatus::Failed);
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

it('EPay::fake routes every driver to the fake', function () {
    EPay::fake();
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CO-10'), 'esewa');
    EPay::assertInitiated('CO-10', fn ($req) => $req->amount->paisa === 1000);
});
