<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Events\CallbackRejected;
use Anil\EPay\Events\ProviderError;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Tests\Support\SignedHookDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function monitored(string $reference, array $values = []): Transaction
{
    return Transaction::forceCreate($values + [
        'reference' => $reference, 'driver' => 'khalti', 'provider' => 'khalti', 'mode' => 'sandbox', 'status' => PaymentStatus::Pending,
        'amount' => 10000, 'currency' => 'NPR', 'provider_reference' => 'PIDX-'.$reference,
    ]);
}

function hideAfter(int $failures): void
{
    config(['epay.health.hide_after' => $failures]);
    test()->configureDriver('khalti', ['secret_key' => 'k']);
}

function methods(): array
{
    return array_column(EPay::available(), 'key');
}

// ---------------------------------------------------------------- events

it('reports a provider that cannot be reached, wherever it is asked', function (string $operation, Closure $ask) {
    Event::fake([ProviderError::class]);
    $this->configureDriver('khalti', ['secret_key' => 'k']);
    monitored('MON-1', ['status' => $operation === 'refund' ? PaymentStatus::Completed : PaymentStatus::Pending]);
    Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://dev.khalti.com/x?token=abc123'));

    rescue($ask, report: false);

    Event::assertDispatchedTimes(ProviderError::class, 1);
    Event::assertDispatched(fn (ProviderError $e) => $e->driver === 'khalti' && $e->operation === $operation && $e->reference === 'MON-'.($operation === 'checkout' ? '2' : '1')
        && $e->isOutage && ! str_contains($e->message, 'abc123'));
})->with([
    'checkout' => ['checkout', fn () => EPay::checkout(PaymentRequest::make(Money::rupees(100), 'MON-2'), 'khalti')],
    'confirm' => ['verify', fn () => EPay::confirm('MON-1')],
    'callback' => ['verify', fn () => test()->get('/epay/callback/khalti?pidx=PIDX-MON-1&purchase_order_id=MON-1&status=Completed')],
    'recheck' => ['verify', fn () => dispatch_sync(new RecheckPendingPayment('MON-1'))],
    'refund' => ['refund', fn () => EPay::refund('MON-1')],
]);

it('separates an outage from a request the provider refused', function (int $http, bool $outage) {
    Event::fake([ProviderError::class]);
    $this->configureDriver('khalti', ['secret_key' => 'k']);
    Http::fake(['*' => Http::response(['detail' => 'no'], $http)]);

    expect(fn () => EPay::checkout(PaymentRequest::make(Money::rupees(100), 'MON-3'), 'khalti'))->toThrow(GatewayException::class);

    Event::assertDispatched(fn (ProviderError $e) => $e->httpStatus === $http && $e->isOutage === $outage);
})->with([[503, true], [401, true], [429, true], [400, false]]);

it('reports rejected callbacks and webhooks with the reason', function () {
    Event::fake([CallbackRejected::class]);
    $this->configureHookBank();
    monitored('MON-4', ['driver' => 'hookbank', 'provider' => 'hookbank']);
    monitored('MON-5');
    $hook = fn (int $paisa, string $secret) => $this->call('POST', '/epay/webhook/hookbank', [], [], [], [
        'HTTP_X_HOOK_SIGNATURE' => SignedHookDriver::sign($body = json_encode(['referenceId' => 'MON-4', 'status' => 'SUCCESS', 'txnAmount' => $paisa]), $secret),
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $hook(10000, 'wrong')->assertStatus(401);
    $hook(1, 'hook-secret')->assertStatus(422);
    $this->get('/epay/callback/fake?reference=MON-5&status=completed&amount=10000&signature=ok');
    $this->get('/epay/callback/fake?reference=MON-5&status=completed&amount=10000&signature=bad');

    expect(Event::dispatched(CallbackRejected::class)->map(fn ($e) => "{$e[0]->driver} {$e[0]->source} {$e[0]->reason} {$e[0]->reference}")->all())->toBe([
        'hookbank webhook signature MON-4', 'hookbank webhook amount MON-4', 'fake callback other MON-5', 'fake callback signature MON-5',
    ]);
});

// ---------------------------------------------------------------- hiding a failing provider

it('hides a provider after repeated outages and brings it back later', function () {
    hideAfter(3);
    monitored('MON-6');
    Http::fake(['*' => Http::response('down', 503)]);

    foreach (range(1, 3) as $i) {
        expect(methods())->toContain('khalti');
        rescue(fn () => EPay::confirm('MON-6'), report: false);
    }
    expect(methods())->not->toContain('khalti')->toContain('esewa');

    $this->travel(11)->minutes();
    expect(methods())->toContain('khalti');
});

it('starts counting again after the provider answers', function () {
    hideAfter(2);
    monitored('MON-7');
    Http::fakeSequence('*')->push('down', 503)->push(['pidx' => 'PIDX-MON-7', 'status' => 'Pending', 'total_amount' => 10000])->push('down', 503);

    foreach (range(1, 3) as $i) {
        rescue(fn () => EPay::confirm('MON-7'), report: false);
    }

    expect(methods())->toContain('khalti');
});

it('never hides every method, a refused request or anything by default', function () {
    hideAfter(1);
    monitored('MON-8');
    Http::fake(['*' => Http::response(['detail' => 'bad'], 400)]);
    rescue(fn () => EPay::checkout(PaymentRequest::make(Money::rupees(100), 'MON-9'), 'khalti'), report: false);
    expect(methods())->toContain('khalti');

    config(['epay.drivers' => ['khalti' => config('epay.drivers.khalti')]]);
    app()->forgetInstance(EPayManager::class);
    EPay::clearResolvedInstances();
    app(EPayManager::class)->health()->failed('khalti');
    expect(app(EPayManager::class)->health()->isHidden('khalti'))->toBeTrue()->and(methods())->toBe(['khalti']);

    Cache::flush();
    config(['epay.health.hide_after' => 0]);
    foreach (range(1, 20) as $i) {
        app(EPayManager::class)->health()->failed('khalti');
    }
    expect(app(EPayManager::class)->health()->isHidden('khalti'))->toBeFalse();
});

it('hides a method for one merchant without hiding it for others', function () {
    hideAfter(1);
    $health = app(EPayManager::class)->health();
    $health->failed('khalti', 'shop-a');

    expect($health->isHidden('khalti', 'shop-a'))->toBeTrue()->and($health->isHidden('khalti', 'shop-b'))->toBeFalse()->and($health->isHidden('khalti'))->toBeFalse();
});

// ---------------------------------------------------------------- epay:report

it('reports success rate, open payments and failures by provider', function () {
    $this->freezeSecond();
    foreach (['completed', 'completed', 'partially_refunded', 'failed'] as $i => $status) {
        monitored("REP-$i", ['status' => $status, 'refunded_amount' => $status === 'partially_refunded' ? 2500 : 0, 'failure_reason' => $status === 'failed' ? 'Insufficient balance' : null]);
    }
    monitored('REP-5', ['created_at' => now()->subHours(5), 'next_recheck_at' => now()->addHour()]);
    monitored('REP-6', ['status' => 'ambiguous']);
    monitored('REP-7', ['driver' => 'esewa', 'provider' => 'esewa', 'status' => 'completed', 'mode' => 'live']);
    monitored('REP-8', ['created_at' => now()->subDays(40)]);

    expect(Artisan::call('epay:report', ['--json' => true]))->toBe(0);
    $report = json_decode(Artisan::output(), true);

    expect(array_column($report['providers'], 'driver'))->toBe(['esewa', 'khalti'])
        ->and($report['providers'][1])->toMatchArray([
            'mode' => 'sandbox', 'payments' => 6, 'paid' => 3, 'failed' => 1, 'open' => 2, 'needs_review' => 1, 'success_rate' => 75,
            'paid_amount' => '300.00', 'refunded_amount' => '25.00', 'oldest_open_minutes' => 300, 'hidden' => false,
        ])
        ->and($report['failures'])->toBe([['driver' => 'khalti', 'mode' => 'sandbox', 'reason' => 'Insufficient balance', 'count' => 1]]);

    Artisan::call('epay:report', ['--json' => true, '--mode' => 'live', '--days' => 60]);
    expect(array_column(json_decode(Artisan::output(), true)['providers'], 'driver'))->toBe(['esewa']);

    $this->artisan('epay:report')->expectsOutputToContain('75%')->expectsOutputToContain('Insufficient balance')->assertSuccessful();
    $this->artisan('epay:report', ['--days' => 'x'])->assertFailed();
});

it('counts an unreadable answer as an outage, but not a refusal sent with status 200', function (mixed $body, bool $outage) {
    Event::fake([ProviderError::class]);
    $this->configureDriver('khalti', ['secret_key' => 'k']);
    Http::fake(['*' => Http::response($body)]);

    expect(fn () => EPay::checkout(PaymentRequest::make(Money::rupees(100), 'MON-10'), 'khalti'))->toThrow(GatewayException::class);

    Event::assertDispatched(fn (ProviderError $e) => $e->isOutage === $outage);
})->with(['maintenance page' => ['<html>maintenance</html>', true], 'refusal' => [['detail' => 'no'], false]]);

it('refuses a malformed unsigned webhook instead of failing', function (string $driver) {
    $this->configureHookBank();
    $this->configureDriver('nicasia', ['mode' => 'sandbox', 'access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 's']);
    $this->configureHookBank();
    $junk = ['referenceId' => ['x' => 1], 'req_reference_number' => ['x' => 1], 'reference' => ['x' => 1]];

    $this->postJson("/epay/webhook/{$driver}", $junk)->assertStatus(401);
})->with(['hookbank', 'nicasia']);
