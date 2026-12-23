<?php

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Enums\RefundStatus;
use Anil\EPay\Events\PaymentPending;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Events\RefundProcessed;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/** @param array{lookup?: mixed, refund?: mixed} $responses */
function startKhalti(string $reference, array $responses = []): void
{
    test()->configureDriver('khalti', ['secret_key' => 'test-key', 'mode' => 'sandbox']);
    Http::fake([
        '*initiate/' => Http::response(['pidx' => 'PIDX-1', 'payment_url' => 'https://pay.test']),
        '*lookup/' => $responses['lookup'] ?? khaltiLookup('Completed'),
        '*refund/' => $responses['refund'] ?? Http::response(['detail' => 'ok']),
    ]);
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'khalti');
}

function khaltiLookup(string $status)
{
    return Http::response(['pidx' => 'PIDX-1', 'total_amount' => 10000, 'status' => $status, 'transaction_id' => 'TXN-1']);
}

/** @return array<int, array> */
function refundBodies(): array
{
    return Http::recorded(fn (Request $r) => str_contains($r->url(), 'refund'))
        ->map(fn ($pair) => (array) json_decode($pair[0]->body(), true))->values()->all();
}

function payment(string $reference): Transaction
{
    return Transaction::reference($reference)->firstOrFail();
}

function startFake(string $reference, ?PaymentStatus $settled = null): void
{
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'fake');
    if ($settled) {
        FakeDriver::settle($reference, $settled);
        EPay::confirm($reference);
    }
}

function fakeResult(string $reference, PaymentStatus $status = PaymentStatus::Completed, ?Money $amount = null, bool $verified = true, array $meta = []): PaymentResult
{
    return new PaymentResult($status, Provider::Fake, $reference, amount: $amount, verified: $verified, meta: $meta);
}

// ---------------------------------------------------------------- callbacks

it('ignores a forged cancellation on the callback url', function () {
    startKhalti('SAFE-1', ['lookup' => khaltiLookup('Pending')]);

    $this->get('/epay/callback/khalti?purchase_order_id=SAFE-1&pidx=PIDX-1&status=User%20canceled')->assertRedirect();

    expect(payment('SAFE-1')->status)->toBe(PaymentStatus::Pending);
});

it('verifies with the provider reference stored at checkout, not the one in the callback', function () {
    startKhalti('SAFE-2');

    $this->get('/epay/callback/khalti?purchase_order_id=SAFE-2&pidx=ANOTHER-PAYMENT&status=Completed');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'lookup') && $r['pidx'] === 'PIDX-1');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'lookup') && $r['pidx'] === 'ANOTHER-PAYMENT');
});

it('keeps the payment open and queues a recheck when the provider is unreachable', function (string $route) {
    startKhalti('SAFE-3', ['lookup' => Http::failedConnection()]);
    Queue::fake();

    $this->get("/epay/{$route}/khalti?purchase_order_id=SAFE-3&pidx=PIDX-1&status=Completed")
        ->assertRedirectContains('status=pending');

    expect(payment('SAFE-3')->status->needsRecheck())->toBeTrue();
    Queue::assertPushed(RecheckPendingPayment::class, 1);
})->with(['callback', 'cancel']);

it('accepts POST callbacks without a CSRF token', function (string $route) {
    app()['env'] = 'production'; // Laravel skips CSRF checks while the environment is "testing".

    $this->post("/epay/{$route}/esewa", ['data' => 'invalid'])->assertRedirect();
})->with(['callback', 'cancel']);

it('does not call the provider for a callback that matches no payment', function (string $query) {
    test()->configureDriver('khalti', ['secret_key' => 'test-key', 'mode' => 'sandbox']);
    Http::fake();

    $this->get("/epay/callback/khalti{$query}")->assertRedirectContains('status=unknown');

    Http::assertNothingSent();
    expect(Transaction::count())->toBe(0);
})->with(['no reference' => '', 'unknown reference' => '?purchase_order_id=NOPE&pidx=X&status=Completed']);

// ---------------------------------------------------------------- fake driver

it('refuses the testing drivers in production even in sandbox mode', function (string $driver) {
    app()['env'] = 'production';

    expect(fn () => EPay::driver($driver))->toThrow(ConfigurationException::class);
    $this->get("/epay/callback/{$driver}?reference=ANY&status=completed")->assertNotFound();
})->with(['fake', 'log']);

it('allows a testing driver in production when explicitly enabled', function () {
    app()['env'] = 'production';
    test()->configureDriver('fake', ['driver' => 'fake', 'allow_live' => true]);

    expect(EPay::driver('fake'))->toBeInstanceOf(FakeDriver::class);
});

// ---------------------------------------------------------------- recorded results

it('does not complete a payment from an unverified result', function (string $from) {
    Event::fake([PaymentSucceeded::class]);
    startFake('SAFE-4');
    payment('SAFE-4')->update(['status' => $from]);

    EPay::recorder()->recordResult(fakeResult('SAFE-4', amount: Money::rupees(100), verified: false), 'fake');

    expect(payment('SAFE-4')->status)->not->toBe(PaymentStatus::Completed);
    Event::assertNotDispatched(PaymentSucceeded::class);
})->with(['initiated', 'cancelled', 'failed', 'expired']);

it('completes a cancelled payment from a verified result with the right amount', function () {
    startFake('SAFE-5');
    payment('SAFE-5')->update(['status' => 'cancelled']);

    EPay::recorder()->recordResult(fakeResult('SAFE-5', amount: Money::rupees(100)), 'fake');

    expect(payment('SAFE-5')->status)->toBe(PaymentStatus::Completed);
});

it('does not complete a payment when the provider reports no amount', function () {
    Event::fake([PaymentSucceeded::class]);
    startFake('SAFE-6');

    EPay::recorder()->recordResult(fakeResult('SAFE-6'), 'fake');

    expect(payment('SAFE-6')->status)->toBe(PaymentStatus::Ambiguous);
    Event::assertNotDispatched(PaymentSucceeded::class);
});

it('completes and marks a payment whose provider cannot report amounts', function () {
    Event::fake([PaymentSucceeded::class]);
    startFake('SAFE-7');

    EPay::recorder()->recordResult(fakeResult('SAFE-7', meta: ['amount_unverified' => true]), 'fake');

    expect(payment('SAFE-7')->status)->toBe(PaymentStatus::Completed)
        ->and(payment('SAFE-7')->meta['amount_unverified'])->toBeTrue();
    Event::assertDispatched(PaymentSucceeded::class, fn ($e) => $e->result->meta['amount_unverified'] === true);
});

it('confirms a MyPay payment, which never reports an amount', function () {
    test()->configureDriver('mypay', ['merchant_id' => 'M', 'secret_key' => 'K', 'username' => 'U', 'password' => 'P']);
    Http::fake([
        '*payments-status*' => Http::response(['Status' => 1, 'MerchantTransactionId' => 'MTID-1']),
        '*' => Http::response(['status' => true, 'ReponseCode' => 1, 'RedirectURL' => 'https://pay.test', 'MerchantTransactionId' => 'MTID-1']),
    ]);
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'SAFE-8'), 'mypay');

    $result = EPay::confirm('SAFE-8');

    expect($result->isVerifiedSuccess())->toBeTrue()
        ->and(payment('SAFE-8')->status)->toBe(PaymentStatus::Completed);
});

it('confirms a Fonepay QR payment, whose status reports no amount', function () {
    test()->configureDriver('fonepay', ['merchant_code' => 'M', 'secret_key' => 'K', 'qr_username' => 'U', 'qr_password' => 'P']);
    Http::fake([
        '*QrGetStatus*' => Http::response(['paymentStatus' => 'success', 'fonepayTraceId' => 7]),
        '*' => Http::response(['success' => true, 'qrMessage' => '000201', 'status' => 'CREATED', 'statusCode' => 201]),
    ]);
    EPay::qr(PaymentRequest::make(Money::rupees(100), 'SAFE-13'), 'fonepay');

    EPay::confirm('SAFE-13');

    expect(payment('SAFE-13')->status)->toBe(PaymentStatus::Completed)
        ->and(payment('SAFE-13')->meta['amount_unverified'])->toBeTrue();
});

// ---------------------------------------------------------------- rechecks

it('keeps rechecking an unresolved payment on a real queue until attempts run out', function (PaymentStatus $answer) {
    config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]]);
    Schema::create('jobs', function ($table) {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    startFake('SAFE-9');

    $checks = 0;
    Event::listen(function (JobProcessed $e) use (&$checks) {
        $checks += (int) ($e->job->resolveName() === RecheckPendingPayment::class);
    });
    for ($i = 0; $i < 20 && DB::table('jobs')->exists(); $i++) {
        $this->travel(2)->days();
        FakeDriver::willReturn('SAFE-9', $answer);
        Artisan::call('queue:work', ['--once' => true]);
    }

    expect($checks)->toBe(6)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(payment('SAFE-9')->attempts)->toBe(6)
        ->and(payment('SAFE-9')->status)->toBe(PaymentStatus::Ambiguous);
})->with(['pending' => PaymentStatus::Pending, 'not found' => PaymentStatus::NotFound]);

it('does not spend recheck attempts on customer page loads', function () {
    Queue::fake();
    startFake('SAFE-10');
    FakeDriver::settle('SAFE-10', PaymentStatus::Pending);

    foreach (range(1, 10) as $i) {
        $this->get('/epay/callback/fake?reference=SAFE-10&status=pending');
    }

    expect(payment('SAFE-10')->attempts)->toBe(0)
        ->and(payment('SAFE-10')->next_recheck_at)->not->toBeNull();
});

it('does not loop when the queue connection is sync', function () {
    Event::fake([PaymentPending::class]);
    startFake('SAFE-11');
    FakeDriver::settle('SAFE-11', PaymentStatus::Pending);

    EPay::confirm('SAFE-11');

    expect(payment('SAFE-11')->attempts)->toBe(0);
    Event::assertDispatchedTimes(PaymentPending::class, 1);
});

it('includes not-found payments in the epay:recheck scan', function () {
    startFake('SAFE-12');
    payment('SAFE-12')->update(['status' => 'not_found', 'next_recheck_at' => now()]);

    expect(Transaction::dueForRecheck()->count())->toBe(1);
});

// ---------------------------------------------------------------- refunds

it('sends the remaining amount when refunding the rest after a partial refund', function () {
    startKhalti('SAFE-20');
    EPay::confirm('SAFE-20');

    EPay::refund('SAFE-20', Money::rupees(40));
    EPay::refund('SAFE-20');

    expect(refundBodies())->toBe([['amount' => 4000], ['amount' => 6000]])
        ->and(payment('SAFE-20')->status)->toBe(PaymentStatus::Refunded);
});

it('sends a refund request only once when the connection drops', function () {
    $calls = 0;
    startKhalti('SAFE-21', ['refund' => function () use (&$calls) {
        $calls++;

        return Http::failedConnection()(new Request(new GuzzleHttp\Psr7\Request('POST', 'https://x.test')), []);
    }]);
    EPay::confirm('SAFE-21');

    expect(fn () => EPay::refund('SAFE-21'))->toThrow(ConnectionException::class);

    expect($calls)->toBe(1)
        ->and(Refund::first()->status)->toBe(RefundStatus::Unknown);
});

it('treats an unclear provider answer as unknown, not failed', function ($body, int $status) {
    startKhalti('SAFE-22', ['refund' => Http::response($body, $status)]);
    EPay::confirm('SAFE-22');

    expect(fn () => EPay::refund('SAFE-22'))->toThrow(GatewayException::class);

    expect(Refund::first()->status)->toBe(RefundStatus::Unknown);
})->with(['server error' => [['detail' => 'oops'], 500], 'not JSON' => ['<html>', 200]]);

it('treats a clear rejection as failed so it can be retried', function () {
    startKhalti('SAFE-23', ['refund' => Http::response(['detail' => 'Not allowed'], 400)]);
    EPay::confirm('SAFE-23');

    expect(fn () => EPay::refund('SAFE-23'))->toThrow(GatewayException::class);

    expect(Refund::first()->status)->toBe(RefundStatus::Failed);
});

it('blocks another refund while an earlier one is unresolved', function (RefundStatus $status) {
    startFake('SAFE-24', PaymentStatus::Completed);
    Refund::create(['transaction_id' => payment('SAFE-24')->id, 'amount' => 10000, 'currency' => 'NPR', 'status' => $status]);

    expect(fn () => EPay::refund('SAFE-24', Money::rupees(100)))->toThrow(EPayException::class);
    expect(Refund::count())->toBe(1);
})->with(['unknown' => RefundStatus::Unknown, 'pending' => RefundStatus::Pending]);

it('resolves an unknown refund as succeeded or failed', function (bool $succeeded, RefundStatus $refund, PaymentStatus $payment, int $refunded) {
    Event::fake([RefundProcessed::class]);
    startFake('SAFE-25', PaymentStatus::Completed);
    $row = Refund::create(['transaction_id' => payment('SAFE-25')->id, 'amount' => 10000, 'currency' => 'NPR', 'status' => RefundStatus::Unknown]);

    EPay::resolveRefund($row->id, $succeeded, 'PROVIDER-REFUND-1');

    expect($row->fresh()->status)->toBe($refund)
        ->and(payment('SAFE-25')->status)->toBe($payment)
        ->and(payment('SAFE-25')->refunded_amount)->toBe($refunded);
    Event::assertDispatchedTimes(RefundProcessed::class, $succeeded ? 1 : 0);
    expect(fn () => EPay::resolveRefund($row->id, true))->toThrow(EPayException::class);
})->with([
    'succeeded' => [true, RefundStatus::Completed, PaymentStatus::Refunded, 10000],
    'failed' => [false, RefundStatus::Failed, PaymentStatus::Completed, 0],
]);

// ---------------------------------------------------------------- secrets

it('keeps a non-JSON provider body out of logs and exceptions', function () {
    $logged = '';
    Log::listen(function ($entry) use (&$logged) {
        $logged .= $entry->message.json_encode($entry->context);
    });
    startKhalti('SAFE-30', ['lookup' => Http::response('<p>secret_key=TOPSECRET</p>', 500)]);

    try {
        EPay::confirm('SAFE-30');
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $e) {
        expect(json_encode($e->raw))->not->toContain('TOPSECRET')
            ->and($e->getMessage())->not->toContain('TOPSECRET')
            ->and($e->httpStatus)->toBe(500);
    }
    expect($logged)->toContain('Non-JSON response')->not->toContain('TOPSECRET');
});
