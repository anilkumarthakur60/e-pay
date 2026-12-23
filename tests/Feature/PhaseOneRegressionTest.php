<?php

use Anil\EPay\Drivers\Wallet\AbstractRedirectWalletDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Tests\Support\SignedHookDriver;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/*
 * Each test fails when its Phase 1 bug (the number in requirement.md) is put back.
 * The other Phase 1 bugs are covered in the neighbouring files.
 */

function storedPayment(string $reference, string $driver = 'khalti', array $overrides = []): Transaction
{
    return Transaction::create($overrides + [
        'reference' => $reference, 'driver' => $driver, 'provider' => $driver, 'mode' => 'sandbox',
        'status' => PaymentStatus::Pending, 'amount' => 10000, 'currency' => 'NPR',
    ]);
}

function postSignedHook(string $reference, int $paisa)
{
    $body = json_encode(['referenceId' => $reference, 'status' => 'SUCCESS', 'txnAmount' => $paisa]);

    return test()->call('POST', '/epay/webhook/hookbank', [], [], [], [
        'HTTP_X_HOOK_SIGNATURE' => SignedHookDriver::sign($body, 'hook-secret'), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], $body);
}

it('saves the payment before calling the provider (1.1.2)', function () {
    $this->configureDriver('khalti', ['secret_key' => 'k']);
    Http::fake(fn () => throw new ConnectionException('timed out'));

    expect(fn () => EPay::checkout(PaymentRequest::make(Money::rupees(100), 'P1-SAVE'), 'khalti'))->toThrow(ConnectionException::class);

    expect(Transaction::reference('P1-SAVE')->sole()->status)->toBe(PaymentStatus::Initiated);
});

it('links a payment to its order through a morph map (1.1.6)', function () {
    Schema::create('users', fn (Blueprint $table) => $table->id());
    User::unguarded(fn () => User::query()->insert(['id' => 5]));
    Relation::morphMap(['buyer' => User::class]);

    try {
        EPay::checkout(PaymentRequest::make(Money::rupees(100), 'P1-MORPH'), 'fake', User::find(5));

        expect(Transaction::sole()->payable_type)->toBe('buyer')->and(Transaction::sole()->payable)->toBeInstanceOf(User::class);
    } finally {
        Relation::morphMap([], false);
    }
});

it('does not let another driver finish a payment (1.2.3)', function () {
    $this->configureDriver('khalti', ['secret_key' => 'k']);
    storedPayment('P1-DRIVER');

    $this->get('/epay/callback/fake?reference=P1-DRIVER&status=completed&amount=10000&signature=ok');
    expect(fn () => EPay::confirm('P1-DRIVER', 'fake'))->toThrow(EPayException::class, 'was started by driver [khalti]');

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Pending);
});

it('does not ask the provider again about a completed payment unless told to (1.3.3)', function () {
    $this->configureDriver('khalti', ['secret_key' => 'k']);
    storedPayment('P1-DONE', overrides: ['status' => PaymentStatus::Completed, 'provider_reference' => 'PIDX']);
    Http::fake(['*' => Http::response(['pidx' => 'PIDX', 'status' => 'Completed', 'total_amount' => 10000])]);

    expect(EPay::confirm('P1-DONE')->isVerifiedSuccess())->toBeTrue();
    Http::assertNothingSent();

    EPay::confirm('P1-DONE', context: ['force_refresh' => true]);
    Http::assertSentCount(1);
});

it('queues one recheck per payment at a time (1.3.5)', function () {
    Queue::fake();

    RecheckPendingPayment::dispatch('P1-UNIQUE');
    RecheckPendingPayment::dispatch('P1-UNIQUE');
    RecheckPendingPayment::dispatch('P1-OTHER');

    Queue::assertPushedTimes(RecheckPendingPayment::class, 2);
});

it('does not complete a payment from a signed webhook with another amount (1.4.1)', function () {
    Event::fake([PaymentSucceeded::class]);
    $this->configureHookBank();
    storedPayment('P1-AMOUNT', 'hookbank');

    postSignedHook('P1-AMOUNT', 100)->assertStatus(422);
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Pending);
    Event::assertNotDispatched(PaymentSucceeded::class);

    postSignedHook('P1-AMOUNT', 10000)->assertOk();
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
});

it('does not complete a payment in another currency (1.4.1)', function () {
    storedPayment('P1-CURRENCY');
    $paid = new PaymentResult(PaymentStatus::Completed, Provider::Khalti, 'P1-CURRENCY', amount: Money::paisa(10000, 'USD'), verified: true);

    expect(fn () => EPay::recorder()->recordResult($paid, 'khalti'))->toThrow(AmountMismatchException::class);
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Pending);
});

it('converts rupees to paisa exactly (1.4.3)', function (string|int|float $rupees, int $paisa) {
    expect(Money::rupees($rupees)->paisa)->toBe($paisa);
})->with([['0.29', 29], ['1.1', 110], [19.99, 1999], ['70368744177664.01', 7036874417766401], [100, 10000]]);

it('refuses an amount it would have to round (1.4.3)', function (string|float $rupees) {
    Money::rupees($rupees);
})->with(['1.005', 1.005, '99.999', '1e3', '1,000'])->throws(InvalidArgumentException::class);

it('times rechecks per driver (1.5.5)', function () {
    $this->freezeSecond();
    config(['epay.recheck.drivers.fake' => [7, 30]]);

    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'P1-TIMING'), 'fake');

    expect(Transaction::sole()->next_recheck_at->equalTo(now()->addMinutes(7)))->toBeTrue();
});

it('checks when the payment expires, then goes back to the normal timing (1.5.5)', function (int $expiresIn, int $nextCheckIn) {
    $this->freezeSecond();
    storedPayment('P1-EXPIRY', overrides: ['attempts' => 2, 'expires_at' => now()->addMinutes($expiresIn)]);

    EPay::recorder()->recordResult(new PaymentResult(PaymentStatus::Pending, Provider::Khalti, 'P1-EXPIRY', verified: true), 'khalti', 'recheck');

    // The fourth check normally comes after 60 minutes.
    expect(Transaction::sole()->next_recheck_at->equalTo(now()->addMinutes($nextCheckIn)))->toBeTrue();
})->with(['expires first' => [10, 10], 'expires later' => [90, 60], 'already expired' => [-10, 60]]);

it('gives webhooks their own, higher limit (1.6.2)', function () {
    $this->configureHookBank();
    foreach (range(1, 61) as $i) {
        $this->post('/epay/webhook/hookbank')->assertStatus(401);
    }
    $this->get('/epay/cancel/fake?reference=NONE')->assertRedirect();

    foreach (range(1, 59) as $i) {
        $this->get('/epay/cancel/fake?reference=NONE');
    }
    $this->get('/epay/cancel/fake?reference=NONE')->assertStatus(429);
});

it('keeps secrets and contact details out of exceptions and logs (1.7.1, 1.7.2)', function () {
    $private = ['secret_key' => 'live-secret', 'customer' => ['email' => 'sita@example.com', 'phone' => '9800000000']];
    expect(json_encode((new GatewayException('failed', raw: $private))->raw))->not->toContain('live-secret', 'sita@example.com', '9800000000');

    $log = Log::spy();
    (fn () => $this->log('info', 'something', $private))->call(EPay::driver('esewa'));
    $log->shouldHaveReceived('log')->once()->withArgs(fn ($level, $message, $context) => $context['secret_key'] === '[redacted]'
        && $context['customer'] === ['email' => '[redacted]', 'phone' => '[redacted]']);
});

it('does not track an .env file (1.7.4)', function () {
    expect(trim((string) shell_exec('git -C '.escapeshellarg(dirname(__DIR__, 2)).' ls-files .env')))->toBe('');
})->skip(! is_dir(dirname(__DIR__, 2).'/.git'), 'needs the git checkout');

it('rejects a forged callback for a custom driver built on a package driver (1.2.2)', function () {
    $this->configureDriver('mywallet', ['mode' => 'sandbox', 'merchant_id' => 'M', 'secret_key' => 'k']);
    EPay::extend('mywallet', fn ($app, $config, $global) => new class($config, $global) extends AbstractRedirectWalletDriver
    {
        public function name(): string
        {
            return 'mywallet';
        }

        protected function endpointMap(): array
        {
            return ['sandbox' => [], 'live' => []];
        }
    });
    $driver = EPay::driver('mywallet');
    $callback = [];
    foreach (['reference' => 'P1-CUSTOM', 'status' => 'SUCCESS', 'signature' => 'forged'] as $field => $value) {
        $callback[(fn () => $this->callbackField($field))->call($driver)] = $value;
    }

    expect(fn () => $driver->handleCallback($callback))->toThrow(InvalidSignatureException::class, 'mywallet');
});
