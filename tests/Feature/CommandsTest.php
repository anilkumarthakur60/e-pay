<?php

use Anil\EPay\Drivers\Wallet\EsewaDriver;
use Anil\EPay\Drivers\Wallet\KhaltiDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\EPayManager;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Illuminate\Support\Facades\Queue;

it('lists drivers', function () {
    $this->artisan('epay:drivers')->assertSuccessful()->expectsOutputToContain('fake');
});

it('check passes with the default sandbox config', function () {
    $this->artisan('epay:check')->assertSuccessful();
})->skip(fn () => ! class_exists(EsewaDriver::class), 'eSewa driver not built yet');

it('check fails for a misconfigured driver', function () {
    config()->set('epay.drivers.khalti.secret_key', null);
    app()->forgetInstance(EPayManager::class);
    $this->artisan('epay:check', ['driver' => ['khalti']])->assertFailed();
})->skip(fn () => ! class_exists(KhaltiDriver::class), 'Khalti driver not built yet');

it('queues rechecks for due transactions', function () {
    Queue::fake();
    EPay::checkout(PaymentRequest::make(Money::rupees(10), 'CMD-1'), 'fake');
    $this->artisan('epay:recheck')->assertSuccessful();
    Queue::assertPushed(RecheckPendingPayment::class);
});
