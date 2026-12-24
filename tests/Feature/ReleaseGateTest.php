<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Events\PaymentFailed;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

// The release gates in requirement.md section 7, checked for every provider in the config.

function gateProviders(): array
{
    $config = require __DIR__.'/../../config/epay.php';

    return array_values(array_diff(array_keys($config['drivers']), ['fake', 'log']));
}

/** Give a provider a complete set of made-up credentials. */
function gateConfigure(string $name, array $extra = []): void
{
    $config = config("epay.drivers.{$name}");
    $values = $config;
    foreach ($config as $key => $value) {
        $values[$key] = $value ?? (str_ends_with($key, '_url') ? null : "gate-{$key}");
    }
    $pem = fn (string $file) => (string) file_get_contents(__DIR__.'/../Fixtures/certs/'.$file);
    test()->configureDriver($name, $extra + [
        'mode' => 'sandbox',
        'pfx_path' => __DIR__.'/../Fixtures/certs/test.pfx',
        'pfx_password' => 'test1234',
        'nchl_public_cert' => __DIR__.'/../Fixtures/certs/test.pub.pem',
    ] + ($name === 'hbl' ? array_fill_keys(['merchant_signing_key', 'merchant_decryption_key'], $pem('test.key.pem')) + array_fill_keys(['paco_encryption_key', 'paco_signing_key'], $pem('test.pub.pem')) : []) + $values);
}

function gatePayment(string $driver, PaymentStatus $status): Transaction
{
    return Transaction::create([
        'reference' => 'GATE-1', 'driver' => $driver, 'provider' => config("epay.drivers.{$driver}.driver"), 'mode' => 'sandbox',
        'status' => $status, 'amount' => 10000, 'currency' => 'NPR',
    ]);
}

/** Every field name the providers use, so one payload is understood by all of them. */
function gateForgery(string $status): array
{
    $flat = [
        'status' => $status, 'Status' => $status, 'PS' => $status === 'Completed' ? 'true' : 'false', 'RC' => $status === 'Completed' ? 'successful' : 'cancelled',
        'decision' => $status === 'Completed' ? 'ACCEPT' : 'CANCEL', 'reason_code' => '100', 'ResponseCode' => $status === 'Completed' ? '0' : '3',
        'debitStatus' => '000', 'creditStatus' => '000', 'amount' => '100', 'total_amount' => '100', 'P_AMT' => '100', 'R_AMT' => '100', 'TranAmount' => '100', 'auth_amount' => '100.00',
        'BC' => 'FORGED', 'UID' => 'FORGED', 'INI' => 'FORGED', 'DV' => str_repeat('A', 128), 'PID' => 'NBQM',
        'signature' => 'Zm9yZ2Vk', 'signed_field_names' => 'transaction_uuid,status,total_amount,signed_field_names', 'checksum' => 'forged', 'token' => 'forged',
        'transaction_id' => 'FORGED', 'pidx' => 'FORGED', 'TokenId' => 'FORGED', 'MerchantTransactionId' => 'FORGED', 'validationTraceId' => 'FORGED', 'transactionId' => 'FORGED',
    ];
    foreach (['reference', 'transaction_uuid', 'purchase_order_id', 'PRN', 'TXNID', 'txnId', 'OrderId', 'orderId', 'order_id', 'RefId', 'invoiceNo', 'req_reference_number', 'MerchantTxnId', 'merchantTxnId', 'billNumber', 'merchantBillNo', 'referenceId', 'orderNo', 'merchant_transaction_id'] as $field) {
        $flat[$field] = 'GATE-1';
    }

    return $flat + ['data' => base64_encode((string) json_encode($flat))];
}

it('does not run an unconfirmed provider live by accident', function () {
    $blocked = 0;
    foreach (gateProviders() as $name) {
        gateConfigure($name, ['mode' => 'live']);
        try {
            $driver = EPay::driver($name);
            expect($driver->metadata()['verified'])->toBeTrue("{$name} is not confirmed but runs live");
        } catch (ConfigurationException $e) {
            expect($e->getMessage())->toContain('Unverified driver');
            $blocked++;
        }
        gateConfigure($name);
    }

    expect($blocked)->toBeGreaterThan(5);
});

it('does not let a forged message settle or change a payment', function (string $driver, string $claim, string $provider) {
    gateConfigure($driver);
    $answer = match ($provider) {
        'is down' => fn () => throw new ConnectionException('down'),
        'answers nonsense' => fn () => Http::response(['unexpected' => true]),
        default => fn () => Http::response('<html>error</html>', 500),
    };
    Http::fake($answer);
    config(['epay.http.retries' => 0]);

    foreach ([PaymentStatus::Pending, PaymentStatus::Completed] as $status) {
        Transaction::query()->delete();
        $payment = gatePayment($driver, $status);
        foreach (['callback', 'cancel', 'webhook'] as $route) {
            foreach (['get', 'post'] as $method) {
                if ($route === 'webhook' && $method === 'get') {
                    continue;
                }
                $method === 'get'
                    ? $this->get("/epay/{$route}/{$driver}?".http_build_query(gateForgery($claim)))
                    : $this->post("/epay/{$route}/{$driver}", gateForgery($claim));
                $now = $payment->refresh()->status;
                $kept = $status === PaymentStatus::Completed ? $now === $status : $now->needsRecheck();
                expect($kept)->toBeTrue("{$method} {$route} moved a {$status->value} payment to {$now->value}");
            }
        }
    }
})->with(fn () => gateProviders())->with(['Completed', 'Canceled'])->with(['is down', 'answers nonsense', 'fails']);

it('answers a malformed message without an error or a change', function (string $driver) {
    gateConfigure($driver);
    Http::fake(['*' => Http::response(['unexpected' => true])]);
    $payment = gatePayment($driver, PaymentStatus::Pending);
    $lists = array_map(fn () => ['x' => ['y' => '1']], gateForgery('Completed'));

    foreach (['callback', 'cancel', 'webhook'] as $route) {
        foreach ([$lists, ['data' => ['x']], ['data' => base64_encode((string) json_encode($lists))], ['data' => '%%%'], []] as $case => $payload) {
            $status = $this->post("/epay/{$route}/{$driver}?reference=GATE-1", $payload)->getStatusCode();
            expect($status)->toBeLessThan(500, "{$route} case {$case} answered {$status}");
        }
    }
    expect($payment->refresh()->status->needsRecheck())->toBeTrue();
})->with(fn () => gateProviders());

it('completes a payment when the customer closes the browser', function (string $driver, array $start, array $paid, string $statusUrl, array $settings = []) {
    Event::fake([PaymentSucceeded::class]);
    gateConfigure($driver, $settings);
    Http::fake([$statusUrl => Http::response($paid), '*' => Http::response($start)]);

    $request = new PaymentRequest(Money::rupees(100), 'GATE-1');
    in_array($driver, ['fonepay', 'nepalpayqr'], true) ? EPay::qr($request, $driver) : EPay::checkout($request, $driver);
    expect(Transaction::sole()->status->needsRecheck())->toBeTrue();
    $this->travel(2)->minutes();
    $this->artisan('epay:recheck --sync');

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
})->with([
    'eSewa' => ['esewa', [], ['status' => 'COMPLETE', 'total_amount' => 100, 'transaction_uuid' => 'GATE-1', 'ref_id' => 'R'], '*transaction/status*'],
    'Khalti' => ['khalti', ['pidx' => 'P', 'payment_url' => 'https://test-pay.khalti.com/?pidx=P'], ['pidx' => 'P', 'status' => 'Completed', 'total_amount' => 10000], '*lookup*'],
    'connectIPS' => ['connectips', [], ['status' => 'SUCCESS', 'txnAmt' => '10000', 'referenceId' => 'GATE-1'], '*validatetxn*', ['merchant_id' => '123', 'app_id' => 'MER-123-APP-1']],
    'Fonepay QR' => ['fonepay', ['success' => true, 'qrMessage' => '000201', 'status' => 'CREATED'], ['paymentStatus' => 'success', 'fonepayTraceId' => 7], '*QrGetStatus*'],
    'MyPay' => ['mypay', ['status' => true, 'Status' => true, 'ReponseCode' => 1, 'MerchantTransactionId' => 'M', 'RedirectURL' => 'https://pay.test/M'], ['Status' => 1, 'MerchantTransactionId' => 'M'], '*status*'],
]);

// ------------------------------------------------------------------ Fonepay

function gateFonepay(array $extra = []): void
{
    test()->configureDriver('fonepay', $extra + ['mode' => 'sandbox', 'merchant_code' => 'NBQM', 'secret_key' => 'fonepay-secret-1']);
    config(['epay.http.retries' => 0]);
}

function gateFonepayReturn(string $reference): array
{
    $fields = ['PRN' => $reference, 'PID' => 'NBQM', 'PS' => 'true', 'RC' => 'successful', 'UID' => 'TRACE-9', 'BC' => 'BANK-9', 'INI' => 'x', 'P_AMT' => '100.00', 'R_AMT' => '100.00'];

    return $fields + ['DV' => strtoupper(hash_hmac('sha512', implode(',', $fields), 'fonepay-secret-1'))];
}

it('checks a Fonepay payment again with the bank details from its signed return', function (string $how) {
    gateFonepay();
    $down = true;
    Http::fake(function (Request $request) use (&$down) {
        return $down ? throw new ConnectionException('down') : Http::response('<response><success>'.($request['BID'] === 'BANK-9' && $request['UID'] === 'TRACE-9' ? 'true' : 'false').'</success><response_code>successful</response_code></response>');
    });
    EPay::checkout(new PaymentRequest(Money::rupees(100), 'GATE-2'), 'fonepay');
    $this->get('/epay/callback/fonepay?'.http_build_query(gateFonepayReturn('GATE-2')));
    expect(Transaction::sole()->status->needsRecheck())->toBeTrue();

    $down = false;
    $how === 'confirm' ? EPay::confirm('GATE-2') : dispatch_sync(new RecheckPendingPayment('GATE-2', force: true));

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
})->with(['recheck', 'confirm']);

it('does not ask Fonepay with bank details from an unsigned message', function () {
    gateFonepay();
    Http::fake(['*' => Http::response('<response><success>false</success><message>Invalid</message></response>')]);
    EPay::checkout(new PaymentRequest(Money::rupees(100), 'GATE-3'), 'fonepay');

    $this->get('/epay/cancel/fonepay?PRN=GATE-3&BC=FORGED&UID=FORGED&P_AMT=100');

    expect(Transaction::sole()->status->needsRecheck())->toBeTrue();
    Http::assertNothingSent();
});

it('keeps a Fonepay QR open while Fonepay calls an unpaid one failed', function () {
    Event::fake([PaymentFailed::class, PaymentSucceeded::class]);
    gateFonepay(['qr_username' => 'u', 'qr_password' => 'fonepay-qr-pass-1']);
    $answer = 'failed';
    Http::fake([
        '*QrGetStatus*' => function () use (&$answer) {
            return Http::response(['paymentStatus' => $answer, 'fonepayTraceId' => 7]);
        },
        '*' => Http::response(['success' => true, 'qrMessage' => '000201', 'status' => 'CREATED']),
    ]);
    EPay::qr(new PaymentRequest(Money::rupees(100), 'GATE-4'), 'fonepay');

    $this->getJson('/epay/qr/status/GATE-4')->assertJson(['status' => 'pending']);
    Event::assertNotDispatched(PaymentFailed::class);

    $answer = 'success';
    $this->getJson('/epay/qr/status/GATE-4')->assertJson(['status' => 'completed']);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);

    // One that is never paid ends as failed, not as something for a person to look into.
    $answer = 'failed';
    EPay::qr(new PaymentRequest(Money::rupees(100), 'GATE-5'), 'fonepay');
    $this->travel(25)->hours();
    expect(EPay::confirm('GATE-5')->status)->toBe(PaymentStatus::Failed);
});

it('does not use the Fonepay QR status for a payment that has no QR', function () {
    gateFonepay(['qr_username' => 'u', 'qr_password' => 'fonepay-qr-pass-1']);
    Http::fake(['*' => Http::response(['paymentStatus' => 'failed'])]);
    EPay::checkout(new PaymentRequest(Money::rupees(100), 'GATE-6'), 'fonepay');
    $this->travel(25)->hours();

    dispatch_sync(new RecheckPendingPayment('GATE-6', force: true));

    expect(Transaction::sole()->status->needsRecheck())->toBeTrue();
    Http::assertNothingSent();
});
