<?php

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Events\DuplicatePayment;
use Anil\EPay\Events\PaymentUnresolved;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function limitedDriver(string $driver): void
{
    $certs = __DIR__.'/../Fixtures/certs';
    $bank = ['pfx_path' => $certs.'/test.pfx', 'pfx_password' => 'test1234'];
    test()->configureDriver($driver, ['mode' => 'sandbox'] + match ($driver) {
        'khalti' => ['secret_key' => 'k'],
        'fonepay' => ['merchant_code' => 'M', 'secret_key' => 'k', 'qr_username' => 'u', 'qr_password' => 'p'],
        'mypay' => ['merchant_id' => 'M', 'secret_key' => 'k', 'username' => 'u', 'password' => 'p'],
        'connectips', 'npi' => $bank + ['merchant_id' => '1', 'app_id' => 'A', 'app_name' => 'N', 'app_password' => 'P'],
        'nepalpayqr' => $bank + ['acquirer_id' => '1', 'merchant_id' => 'M', 'merchant_name' => 'N', 'merchant_category_code' => '1', 'merchant_city' => 'K', 'merchant_postal_code' => '1', 'store_label' => 'S', 'user_id' => 'U', 'api_username' => 'A', 'api_password' => 'P'],
        default => [],
    });
    Http::fake();
}

// ---------------------------------------------------------------- limits

it('refuses a reference the provider cannot accept, before anything is stored or sent', function (string $driver, string $reference) {
    limitedDriver($driver);

    expect(fn () => EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), $driver))->toThrow(InvalidArgumentException::class, 'reference');

    Http::assertNothingSent();
    expect(Transaction::count())->toBe(0);
})->with([
    ['connectips', str_repeat('A', 21)], ['npi', str_repeat('A', 21)], ['fonepay', str_repeat('A', 26)], ['nepalpayqr', str_repeat('A', 26)],
    ['mypay', 'ABC'], ['esewa', 'ORDER_1'],
]);

it('applies the same checks to QR payments', function (string $reference, int $rupees) {
    limitedDriver('fonepay');
    config(['epay.drivers.fonepay.max_amount_paisa' => 50000]);
    app()->forgetInstance(EPayManager::class);

    expect(fn () => EPay::qr(PaymentRequest::make(Money::rupees($rupees), $reference), 'fonepay'))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
    expect(Transaction::count())->toBe(0);
})->with([[str_repeat('A', 26), 100], ['QR-LIMIT', 501]]);

it('generates a reference the driver accepts', function (string $driver) {
    limitedDriver($driver);

    $reference = EPay::newReference($driver, 'INV-');

    expect($reference)->toStartWith('INV-')->and(strlen($reference))->toBeLessThanOrEqual(20)
        ->and(EPay::newReference($driver, 'INV-'))->not->toBe($reference);
})->with(['connectips', 'fonepay', 'mypay', 'esewa', 'fake']);

it('refuses a prefix that leaves no room to be unique or breaks the format', function (string $driver, string $prefix) {
    limitedDriver($driver);

    expect(fn () => EPay::newReference($driver, $prefix))->toThrow(InvalidArgumentException::class);
})->with([['connectips', str_repeat('A', 15)], ['esewa', 'INV_']]);

it('knows the published Khalti limits', function (string $mode, int $rupees, bool $allowed) {
    test()->configureDriver('khalti', ['secret_key' => 'k', 'mode' => $mode]);
    Http::fake(['*' => Http::response(['pidx' => 'P', 'payment_url' => 'https://pay.test'])]);

    $checkout = fn () => EPay::checkout(PaymentRequest::make(Money::rupees($rupees), "KH-{$mode}-{$rupees}"), 'khalti');

    $allowed ? expect($checkout()->reference)->toBe("KH-{$mode}-{$rupees}") : expect($checkout)->toThrow(InvalidArgumentException::class);
    expect(collect(EPay::available(Money::rupees($rupees)))->contains('key', 'khalti'))->toBe($allowed);
})->with([['sandbox', 9, false], ['sandbox', 10, true], ['sandbox', 200, true], ['sandbox', 201, false], ['live', 201, true], ['live', 9, false]]);

it('lets the application tighten limits and refuses other currencies', function () {
    config(['epay.drivers.esewa.min_amount_paisa' => 5000]);
    app()->forgetInstance(EPayManager::class);

    expect(fn () => EPay::checkout(PaymentRequest::make(Money::rupees(49), 'LIM-1'), 'esewa'))->toThrow(InvalidArgumentException::class, 'Rs 50');
    expect(fn () => EPay::checkout(PaymentRequest::make(Money::rupees(100, 'USD'), 'LIM-2'), 'esewa'))->toThrow(InvalidArgumentException::class, 'USD');
});

it('does not offer testing drivers in production', function () {
    app()['env'] = 'production';

    expect(array_column(EPay::available(), 'key'))->toContain('esewa')->not->toContain('fake')->not->toContain('log');
});

// ---------------------------------------------------------------- duplicate payments

it('reports a duplicate payment once', function () {
    Event::fake([DuplicatePayment::class]);
    $order = (new User)->forceFill(['id' => 1]);
    foreach (['DUP-1', 'DUP-2'] as $reference) {
        EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'fake', $order);
        FakeDriver::settle($reference, PaymentStatus::Completed);
    }

    EPay::confirm('DUP-1');
    Event::assertNotDispatched(DuplicatePayment::class);
    EPay::confirm('DUP-2');
    foreach (['DUP-1', 'DUP-2', 'DUP-2'] as $reference) {
        $this->get("/epay/callback/fake?reference={$reference}&status=completed");
    }

    Event::assertDispatchedTimes(DuplicatePayment::class, 1);
    Event::assertDispatched(DuplicatePayment::class, fn ($e) => $e->transaction->reference === 'DUP-2');
});

it('still counts a partly refunded payment as paid', function () {
    Event::fake([DuplicatePayment::class]);
    $order = (new User)->forceFill(['id' => 1]);
    foreach (['DUP-3', 'DUP-4'] as $reference) {
        EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'fake', $order);
        FakeDriver::settle($reference, PaymentStatus::Completed);
    }
    EPay::confirm('DUP-3');
    EPay::refund('DUP-3', Money::rupees(10));

    EPay::confirm('DUP-4');

    Event::assertDispatchedTimes(DuplicatePayment::class, 1);
});

// ---------------------------------------------------------------- exhausted rechecks

function exhausted(string $reference): Transaction
{
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'fake');
    FakeDriver::settle($reference, PaymentStatus::Pending);
    Transaction::reference($reference)->update(['attempts' => 5]);
    dispatch_sync(new RecheckPendingPayment($reference));

    return Transaction::reference($reference)->firstOrFail();
}

it('reports an exhausted payment for review once and stops scanning it', function () {
    Event::fake([PaymentUnresolved::class]);

    $tx = exhausted('REV-1');
    $this->travel(30)->days();
    $this->artisan('epay:recheck', ['--sync' => true])->assertSuccessful();

    expect($tx->status)->toBe(PaymentStatus::Ambiguous)
        ->and($tx->verified_at)->toBeNull()
        ->and($tx->failure_reason)->toContain('manual review')
        ->and(Transaction::dueForRecheck()->count())->toBe(0)
        ->and(Transaction::needsReview()->pluck('reference')->all())->toBe(['REV-1']);
    Event::assertDispatchedTimes(PaymentUnresolved::class, 1);
});

it('still checks an exhausted payment when asked for it by reference', function () {
    $tx = exhausted('REV-2');
    FakeDriver::settle('REV-2', PaymentStatus::Completed);

    $this->artisan('epay:recheck', ['reference' => ['REV-2'], '--sync' => true])->assertSuccessful();

    expect($tx->fresh()->status)->toBe(PaymentStatus::Completed)->and($tx->fresh()->failure_reason)->toBeNull()
        ->and(Transaction::needsReview()->count())->toBe(0);
});

it('makes a new payment due only after the first delay', function () {
    Queue::fake();
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'REV-3'), 'fake');

    expect(Transaction::dueForRecheck()->count())->toBe(0);
    $this->travel(2)->minutes();
    expect(Transaction::dueForRecheck()->count())->toBe(1);
});

// ---------------------------------------------------------------- epay:check

it('fails when a published test credential is used in live mode', function (string $driver, array $config) {
    limitedDriver($driver);
    test()->configureDriver($driver, $config);

    test()->configureDriver($driver, ['mode' => 'sandbox']);
    $this->artisan('epay:check', ['driver' => [$driver]])->assertSuccessful();
    test()->configureDriver($driver, ['mode' => 'live']);
    $this->artisan('epay:check', ['driver' => [$driver]])->expectsOutputToContain('published test credential')->assertFailed();
})->with([
    'eSewa secret' => ['esewa', ['product_code' => 'MINE', 'secret_key' => '8gBm/:&EnhH.1/q']],
    'eSewa code' => ['esewa', ['product_code' => 'EPAYTEST', 'secret_key' => 'mine']],
    'Fonepay' => ['fonepay', ['merchant_code' => 'MINE', 'secret_key' => 'a7e3512f5032480a83137793cb2021dc']],
    'Fonepay QR' => ['fonepay', ['merchant_code' => 'fonepay123', 'secret_key' => 'fonepay']],
    'MyPay' => ['mypay', ['secret_key' => 'urhYBpW+9sl8NjBb/ek3fzy0OqdXAQAlQw4TWUo92v8=']],
]);

it('checks who can read a key file and where it is kept', function (int $mode, string $directory, bool $ok) {
    $directory = ['public' => public_path(), 'storage' => storage_path('app/public'), 'private' => public_path().'-private'][$directory];
    @mkdir($directory, 0755, true);
    $path = $directory.'/epay-check-test.pfx';
    copy(__DIR__.'/../Fixtures/certs/test.pfx', $path);
    chmod($path, $mode);
    limitedDriver('connectips');
    test()->configureDriver('connectips', ['pfx_path' => $path]);

    $command = $this->artisan('epay:check', ['driver' => ['connectips']]);
    $ok ? $command->assertSuccessful() : $command->assertFailed();
    $command->run();
    unlink($path);
    str_ends_with($directory, '-private') && rmdir($directory);
})->with(['private' => [0600, 'private', true], 'readable by others' => [0644, 'private', false], 'inside public' => [0600, 'public', false], 'in public storage' => [0600, 'storage', false]]);

it('keeps the payment date and history when a finished payment is checked again', function () {
    $this->freezeTime();
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'AGAIN-1'), 'fake');
    $completed = new PaymentResult(PaymentStatus::Completed, Provider::Fake, 'AGAIN-1', amount: Money::rupees(100), verified: true);
    EPay::recorder()->recordResult($completed);
    $paidAt = Transaction::sole()->paid_at;

    $this->travel(1)->hours();
    EPay::recorder()->recordResult($completed);

    expect(Transaction::sole()->paid_at->equalTo($paidAt))->toBeTrue()
        ->and(DB::table('epay_status_history')->count())->toBe(1);
});
