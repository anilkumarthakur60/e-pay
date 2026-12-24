<?php

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\TransactionRecorder;
use Illuminate\Support\Facades\Event;

it('resolves the fake driver', function () {
    expect(EPay::driver('fake'))->toBeInstanceOf(FakeDriver::class);
});

it('throws for unknown driver', function () {
    EPay::driver('nope');
})->throws(ConfigurationException::class);

it('completes a fake payment end to end through the package routes', function () {
    Event::fake([PaymentSucceeded::class]);
    $req = PaymentRequest::make(Money::rupees(250), 'ORDER-1');

    $redirect = EPay::driver('fake')->initiate($req);
    app(TransactionRecorder::class)->recordInitiated('fake', EPay::driver('fake'), $req);

    expect($redirect->url)->toContain('/epay/fake/ORDER-1');

    $this->get($redirect->url)->assertOk()->assertSee('ORDER-1');
    $resp = $this->post($redirect->url, ['outcome' => 'completed']);
    $resp->assertRedirect();
    $cb = $resp->headers->get('Location');

    $this->get($cb)->assertRedirect()->assertRedirectContains('https://shop.test/paid');

    $tx = Transaction::reference('ORDER-1')->first();
    expect($tx->status)->toBe(PaymentStatus::Completed)
        ->and($tx->verified_at)->not->toBeNull()
        ->and($tx->amount)->toBe(25000);
    Event::assertDispatched(PaymentSucceeded::class);
});

it('fails on amount mismatch', function () {
    $req = PaymentRequest::make(Money::rupees(100), 'ORDER-2');
    EPay::driver('fake')->initiate($req);
    FakeDriver::settle('ORDER-2', PaymentStatus::Completed);

    EPay::driver('fake')->verify('ORDER-2', Money::rupees(999));
})->throws(AmountMismatchException::class);

it('refuses live mode for unverified drivers unless explicitly allowed', function () {
    app()['env'] = 'production';
    test()->configureDriver('sbl', ['mode' => 'live']);

    expect(fn () => app(EPayManager::class)->driver('sbl'))
        ->toThrow(ConfigurationException::class, 'Unverified driver');

    test()->configureDriver('sbl', [
        'mode' => 'live',
        'allow_live' => true,
        'profile_id' => 'TEST',
        'access_key' => 'TEST',
        'secret_key' => 'TEST',
    ]);
    expect(app(EPayManager::class)->driver('sbl')->mode()->value)->toBe('live');
});

it('does not offer wallets that lost or never had a licence', function (string $wallet) {
    expect(app(EPayManager::class)->registered())->not->toHaveKey($wallet)
        ->and((require __DIR__.'/../../config/epay.php')['drivers'])->not->toHaveKey($wallet);
})->with(['prabhupay', 'paywell']);

it('still shows stored payments of a removed provider', function () {
    $payment = Transaction::create(['reference' => 'OLD-1', 'driver' => 'prabhupay', 'provider' => 'prabhupay', 'mode' => 'sandbox', 'status' => PaymentStatus::Completed, 'amount' => 10000, 'currency' => 'NPR']);

    expect($payment->fresh())->status->toBe(PaymentStatus::Completed)->provider->toBe('prabhupay');
    $this->artisan('epay:report')->assertSuccessful();
    $this->artisan('epay:status OLD-1')->expectsOutputToContain('OLD-1');
});
