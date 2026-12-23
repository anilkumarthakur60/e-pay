<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\RefundStatus;
use Anil\EPay\Exceptions\ReferenceAlreadyUsedException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Models\Webhook;
use Anil\EPay\Signers\RsaSigner;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Every provider answer takes a moment, so all processes are inside the race at once. */
function slowProvider(): void
{
    test()->configureDriver('khalti', ['secret_key' => 'k', 'mode' => 'sandbox']);
    $answer = function (string $call, array $body) {
        test()->write('call', $call);
        usleep(100000);

        return Http::response($body);
    };
    Http::fake([
        '*initiate/' => fn ($r) => $answer('initiate', ['pidx' => 'P-'.$r['purchase_order_id'], 'payment_url' => 'https://pay.test']),
        '*lookup/' => fn ($r) => $answer('lookup', ['pidx' => $r['pidx'], 'total_amount' => 10000, 'status' => 'Completed', 'transaction_id' => 'T']),
        '*refund/' => fn () => $answer('refund', ['detail' => 'Transaction refund successful.']),
    ]);
}

function raceCheckout(string $reference, mixed $payable = null): void
{
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'khalti', $payable);
}

it('completes a payment once when callback, recheck and confirm arrive together', function () {
    slowProvider();
    raceCheckout('RACE-1');

    $errors = $this->simultaneously([
        fn () => $this->get('/epay/callback/khalti?pidx=P-RACE-1&purchase_order_id=RACE-1&status=Completed')->assertRedirect(),
        fn () => $this->get('/epay/callback/khalti?pidx=P-RACE-1&purchase_order_id=RACE-1&status=Completed')->assertRedirect(),
        fn () => dispatch_sync(new RecheckPendingPayment('RACE-1')),
        fn () => dispatch_sync(new RecheckPendingPayment('RACE-1', force: true)),
        fn () => EPay::confirm('RACE-1'),
        fn () => EPay::confirm('RACE-1'),
    ]);

    expect($errors)->toBe([])
        // At least two really overlapped; one that starts late finds the payment completed and need not ask.
        ->and(count($this->written('call', 'lookup')))->toBeGreaterThan(1)
        ->and($this->written('event', 'PaymentSucceeded'))->toHaveCount(1)
        ->and(Transaction::sole()->status)->toBe(PaymentStatus::Completed)
        ->and(DB::table('epay_status_history')->count())->toBe(1);
});

it('stores and applies a webhook once when it is delivered several times together', function () {
    $certs = __DIR__.'/../Fixtures/certs';
    $this->configureDriver('npi', [
        'mode' => 'sandbox', 'merchant_id' => 'M', 'app_id' => 'A', 'app_name' => 'N', 'app_password' => 'P',
        'pfx_path' => $certs.'/test.pfx', 'pfx_password' => 'test1234', 'nchl_public_cert' => $certs.'/test.cert.pem',
    ]);
    Transaction::create(['reference' => 'RACE-2', 'driver' => 'npi', 'provider' => 'npi', 'mode' => 'sandbox', 'status' => 'pending', 'amount' => 10000, 'currency' => 'NPR']);
    $body = json_encode(['referenceId' => 'RACE-2', 'status' => 'SUCCESS', 'txnAmount' => 10000, 'transactionId' => 'T-1']);
    $signature = RsaSigner::fromPem((string) file_get_contents($certs.'/test.key.pem'))->signBase64($body);

    $errors = $this->simultaneously(array_fill(0, 6, fn () => $this->call('POST', '/epay/webhook/npi', [], [], [],
        ['HTTP_X_NCHL_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)->assertOk()));

    expect($errors)->toBe([])
        ->and($this->written('event', 'PaymentSucceeded'))->toHaveCount(1)
        ->and(Webhook::sole()->status)->toBe('completed')
        ->and(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
});

it('sends one refund when several are requested together', function () {
    slowProvider();
    raceCheckout('RACE-3');
    EPay::confirm('RACE-3');

    $errors = $this->simultaneously(array_fill(0, 5, fn () => EPay::refund('RACE-3')));

    expect($errors)->toHaveCount(4)
        ->and($this->written('call', 'refund'))->toHaveCount(1)
        ->and(Refund::sole()->status)->toBe(RefundStatus::Completed)
        ->and(Transaction::sole()->refunded_amount)->toBe(10000);
});

it('reports a duplicate when two attempts for one order finish together', function () {
    slowProvider();
    $order = (new User)->forceFill(['id' => 1]);
    raceCheckout('RACE-4A', $order);
    raceCheckout('RACE-4B', $order);

    $errors = $this->simultaneously([fn () => EPay::confirm('RACE-4A'), fn () => EPay::confirm('RACE-4B')]);

    expect($errors)->toBe([])
        ->and($this->written('event', 'PaymentSucceeded'))->toHaveCount(2)
        ->and($this->written('event', 'DuplicatePayment'))->not->toBeEmpty();
});

it('starts one payment when the same reference is submitted several times together', function () {
    slowProvider();

    $errors = $this->simultaneously(array_fill(0, 5, fn () => raceCheckout('RACE-5')));

    expect($errors)->toBe(array_fill(0, 4, ReferenceAlreadyUsedException::class))
        ->and($this->written('call', 'initiate'))->toHaveCount(1)
        ->and(Transaction::count())->toBe(1);
});
