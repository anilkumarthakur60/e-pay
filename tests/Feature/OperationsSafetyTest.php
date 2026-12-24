<?php

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\Drivers\Bank\FonepayDriver;
use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\Redactor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

function fakePayment(string $reference, ?PaymentStatus $settled = null): Transaction
{
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'fake');
    if ($settled) {
        FakeDriver::settle($reference, $settled);
        EPay::confirm($reference);
    }

    return Transaction::reference($reference)->firstOrFail();
}

/** Signed Cybersource webhook body for the nicasia instance. */
function signedCardWebhook(string $reference): array
{
    $fields = [
        'req_reference_number' => $reference, 'decision' => 'ACCEPT', 'reason_code' => '100', 'transaction_id' => 'T1',
        'req_amount' => '100.00', 'auth_amount' => '100.00', 'req_currency' => 'NPR',
        'signed_date_time' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $fields['signed_field_names'] = implode(',', [...array_keys($fields), 'signed_field_names']);
    $signed = collect(explode(',', $fields['signed_field_names']))->map(fn ($name) => "{$name}={$fields[$name]}")->implode(',');

    return $fields + ['signature' => base64_encode(hash_hmac('sha256', $signed, 'secret', true))];
}

// ---------------------------------------------------------------- manual refunds

it('refuses a manual refund for a payment that was never completed', function (PaymentStatus $status) {
    $tx = fakePayment('OPS-1');
    $tx->update(['status' => $status]);

    expect(fn () => EPay::recordManualRefund('OPS-1'))->toThrow(EPayException::class, 'not refundable');

    expect($tx->fresh()->status)->toBe($status)->and(Refund::count())->toBe(0);
})->with([PaymentStatus::Initiated, PaymentStatus::Failed, PaymentStatus::Refunded]);

it('records a manual refund for a completed payment', function () {
    fakePayment('OPS-2', PaymentStatus::Completed);

    EPay::recordManualRefund('OPS-2', Money::rupees(30), 'Refunded in dashboard', 'DASH-1');

    $tx = Transaction::reference('OPS-2')->first();
    expect($tx->status)->toBe(PaymentStatus::PartiallyRefunded)->and($tx->refunded_amount)->toBe(3000);
});

// ---------------------------------------------------------------- mode

it('ignores a callback when the driver mode differs from the payment mode', function (string $route) {
    $tx = fakePayment('OPS-3');
    $tx->update(['mode' => 'live']);
    FakeDriver::settle('OPS-3', PaymentStatus::Completed);

    $this->get("/epay/{$route}/fake?reference=OPS-3&status=completed")->assertRedirect();

    expect($tx->fresh()->status)->toBe(PaymentStatus::Initiated)->and($tx->fresh()->callback_payload)->toBeNull();
})->with(['callback', 'cancel']);

it('ignores a webhook when the driver mode differs from the payment mode', function (?string $queue) {
    config(['epay.webhooks.queue' => $queue]);
    test()->configureDriver('nicasia', ['access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 'secret', 'mode' => 'sandbox']);
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'OPS-4'), 'nicasia');
    $tx = Transaction::reference('OPS-4')->first();
    $tx->update(['mode' => 'live']);

    $this->withoutExceptionHandling([EPayException::class]);
    try {
        $this->postJson('/epay/webhook/nicasia', signedCardWebhook('OPS-4'));
    } catch (EPayException) {
        // A sync queue surfaces the job's exception here.
    }

    expect($tx->fresh()->status)->toBe(PaymentStatus::Initiated);
})->with(['inline' => null, 'queued' => 'default']);

it('still completes a webhook in the matching mode', function () {
    test()->configureDriver('nicasia', ['access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 'secret', 'mode' => 'sandbox']);
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'OPS-5'), 'nicasia');

    $this->postJson('/epay/webhook/nicasia', signedCardWebhook('OPS-5'))->assertOk();

    expect(Transaction::reference('OPS-5')->first()->status)->toBe(PaymentStatus::Completed);
});

it('refuses to refund with credentials for another mode', function () {
    $tx = fakePayment('OPS-6', PaymentStatus::Completed);
    $tx->update(['mode' => 'live']);

    expect(fn () => EPay::refund('OPS-6'))->toThrow(EPayException::class, 'mode');
    expect(Refund::count())->toBe(0);
});

// ---------------------------------------------------------------- live mode and verification

it('blocks live mode for an unverified driver however it is reached', function (Closure $resolve) {
    config(['epay.drivers.mywallet' => ['driver' => 'cellpay', 'mode' => 'live', 'merchant_id' => 'm', 'secret_key' => 's']]);
    config(['epay.drivers.mybank' => ['driver' => 'cybersource', 'mode' => 'live', 'access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 's']]);
    app()->forgetInstance(EPayManager::class);

    expect($resolve)->toThrow(ConfigurationException::class, 'Unverified driver');
})->with([
    'renamed wallet' => fn () => EPay::driver('mywallet'),
    'renamed bank' => fn () => EPay::driver('mybank'),
    'runtime credentials' => fn () => EPay::withCredentials('sbl', ['mode' => 'live', 'access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 's']),
]);

it('refuses testing drivers in production through runtime credentials', function () {
    app()['env'] = 'production';

    expect(fn () => EPay::withCredentials('fake', []))->toThrow(ConfigurationException::class);
});

it('reports verification per bank, not per gateway', function (string $bank, bool $verified) {
    test()->configureDriver($bank, ['access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 's', 'mode' => 'sandbox']);

    expect(EPay::driver($bank)->metadata()['verified'])->toBe($verified);
    Artisan::call('epay:drivers');
    $row = collect(explode("\n", Artisan::output()))->first(fn ($line) => str_contains($line, "| {$bank} "));
    expect(str_contains($row, 'unverified'))->toBe(! $verified);
})->with([['nicasia', true], ['gibl', true], ['laxmi', true], ['sbl', false], ['ebl', false], ['nimb', false]]);

it('lists a custom driver that has a string name', function () {
    config(['epay.drivers.acme' => ['driver' => 'acme', 'label' => 'Acme Pay', 'verified' => true]]);
    app()->forgetInstance(EPayManager::class);
    EPay::extend('acme', fn ($app, $config, $global) => new class($config, $global) extends AbstractDriver
    {
        public function name(): Provider|string
        {
            return 'acme';
        }

        protected function endpointMap(): array
        {
            return ['sandbox' => [], 'live' => []];
        }

        public function initiate(PaymentRequest $request): PaymentRedirect
        {
            return PaymentRedirect::get('https://acme.test', $request->reference);
        }

        public function handleCallback(array $payload): PaymentResult
        {
            return $this->verify($payload['reference']);
        }

        public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
        {
            return $this->result(PaymentStatus::Completed, $reference, 'A1', $expectedAmount, [], true);
        }

        public function referenceFromCallback(array $payload): ?string
        {
            return $payload['reference'] ?? null;
        }
    });
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'OPS-7'), 'acme');

    expect(EPay::confirm('OPS-7')->isVerifiedSuccess())->toBeTrue();
    Artisan::call('epay:drivers');
    expect(Artisan::output())->toContain('Acme Pay')->not->toContain('isVerified()');
});

// ---------------------------------------------------------------- redaction

it('masks customer contact details and credentials whatever the key style', function (string $key) {
    expect(Redactor::redact(['outer' => [$key => '9800000000']]))->toBe(['outer' => [$key => '[redacted]']]);
})->with([
    'Msisdn', 'payerMobile', 'mobile_number', 'MobileNo', 'bill_to_email', 'customerEmail', 'req_bill_to_phone', 'ContactNumber',
    'esewa_id', 'khaltiId', 'WalletId', 'secret_key', 'client-secret', 'ApiPassword', 'access_token', 'X-Api-Key',
]);

it('keeps fields support staff need', function (string $key) {
    expect(Redactor::redact([$key => 'value']))->toBe([$key => 'value']);
})->with(['status', 'transaction_id', 'signed_field_names', 'error_key', 'pidx', 'amount', 'reference', 'instrument', 'total_amount']);

// ---------------------------------------------------------------- QR page

function fonepayQrPayment(string $reference): void
{
    test()->configureDriver('fonepay', ['merchant_code' => 'M', 'secret_key' => 'K', 'qr_username' => 'U', 'qr_password' => 'P']);
    Http::fake([
        '*QrGetStatus*' => Http::failedConnection(),
        '*' => Http::response(['success' => true, 'qrMessage' => '000201010212EMV', 'status' => 'CREATED', 'statusCode' => 201]),
    ]);
    expect(EPay::qr(PaymentRequest::make(Money::rupees(100), $reference), 'fonepay')->qrString)->toBe('000201010212EMV');
    expect(EPay::driver('fonepay'))->toBeInstanceOf(FonepayDriver::class);
}

it('shows a scannable code and a countdown on the QR page', function () {
    fonepayQrPayment('OPS-8');
    Transaction::reference('OPS-8')->update(['expires_at' => now()->addMinutes(5)]);

    $this->get('/epay/qr/OPS-8')->assertOk()
        ->assertSee('<svg', false)
        ->assertSee('data-expires="'.now()->addMinutes(5)->format('Y-m-d\TH:i'), false);
});

it('shows the QR page for a payment that has no code', function () {
    fakePayment('OPS-9');

    $this->get('/epay/qr/OPS-9')->assertOk()->assertDontSee('<svg', false);
});

it('redirects from the QR page to a real address when no urls are configured', function () {
    fonepayQrPayment('OPS-10');
    config(['epay.urls.success' => null, 'epay.urls.failure' => null]);

    $this->get('/epay/qr/OPS-10')->assertOk()->assertDontSee('assign(null)', false);
});

it('checks the payment at once when Fonepay announces it on its socket', function (string $url, bool $used) {
    test()->configureDriver('fonepay', ['merchant_code' => 'M', 'secret_key' => 'K', 'qr_username' => 'U', 'qr_password' => 'P']);
    Http::fake(['*' => Http::response(['success' => true, 'qrMessage' => '000201010212EMV', 'status' => 'CREATED', 'thirdpartyQrWebSocketUrl' => $url])]);
    EPay::qr(PaymentRequest::make(Money::rupees(100), 'OPS-SOCKET'), 'fonepay');

    $page = $this->get('/epay/qr/OPS-SOCKET')->assertOk()->assertSee('setInterval(poll', false);
    $used ? $page->assertSee('new WebSocket("wss:\\/\\/ws.fonepay.test\\/a")', false) : $page->assertDontSee('new WebSocket', false);
})->with([['wss://ws.fonepay.test/a', true], ['ws://ws.fonepay.test/a', false], ['javascript:alert(1)', false], ['', false]]);

it('answers a QR status poll with the stored status when the provider is down', function () {
    fonepayQrPayment('OPS-11');

    $this->get('/epay/qr/status/OPS-11')->assertOk()->assertExactJson(['status' => 'initiated']);
});

it('saves the expiry even when the provider gives no reference', function () {
    config(['epay.drivers.expiring' => ['driver' => 'expiring']]);
    app()->forgetInstance(EPayManager::class);
    EPay::extend('expiring', fn ($app, $config, $global) => new class($config, $global) extends FakeDriver
    {
        public function initiate(PaymentRequest $request): PaymentRedirect
        {
            return PaymentRedirect::get('https://pay.test', $request->reference, null, now()->addMinutes(10));
        }
    });
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'OPS-12'), 'expiring');

    expect(Transaction::reference('OPS-12')->first()->expires_at?->isFuture())->toBeTrue();
});
