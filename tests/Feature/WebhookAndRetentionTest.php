<?php

use Anil\EPay\Drivers\Bank\NepalPayQrDriver;
use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Enums\RefundStatus;
use Anil\EPay\Events\RefundProcessed;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\ProcessWebhook;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Models\Webhook;
use Anil\EPay\Signers\RsaSigner;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const BANK_CERTS = __DIR__.'/../Fixtures/certs';

function hookPayment(string $reference, string $driver = 'fake', ?string $providerReference = null): void
{
    Transaction::create([
        'reference' => $reference, 'driver' => $driver, 'provider' => $driver, 'mode' => 'sandbox', 'status' => PaymentStatus::Pending,
        'amount' => 10000, 'currency' => 'NPR', 'provider_reference' => $providerReference,
    ]);
}

function hookStatus(string $reference): PaymentStatus
{
    return Transaction::reference($reference)->firstOrFail()->status;
}

function configureNpi(array $overrides = []): void
{
    test()->configureDriver('npi', array_merge([
        'mode' => 'sandbox', 'merchant_id' => 'M', 'app_id' => 'A', 'app_name' => 'N', 'app_password' => 'P',
        'pfx_path' => BANK_CERTS.'/test.pfx', 'pfx_password' => 'test1234', 'nchl_public_cert' => BANK_CERTS.'/test.cert.pem',
    ], $overrides));
}

function bankSign(string $message): string
{
    return RsaSigner::fromPem((string) file_get_contents(BANK_CERTS.'/test.key.pem'))->signBase64($message);
}

/** Post a webhook whose signature is in a header and covers the raw body. */
function postNpi(string $reference, array $server = [], bool $sign = true, string $status = 'SUCCESS')
{
    $body = json_encode(['referenceId' => $reference, 'status' => $status, 'txnAmount' => 10000, 'transactionId' => 'T-1', 'payerMobile' => '9800000000']);
    if ($sign) {
        $server['HTTP_X_NCHL_SIGNATURE'] = bankSign($body);
    }

    return test()->call('POST', '/epay/webhook/npi', [], [], [], $server + ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
}

// ---------------------------------------------------------------- storage and replay

it('stores a webhook before processing it, so a failure is not lost', function () {
    configureNpi();
    hookPayment('HOOK-1', 'esewa'); // started by another driver, so processing fails

    postNpi('HOOK-1')->assertStatus(422);

    expect(Webhook::sole()->status)->toBe('failed')->and(Webhook::sole()->reference)->toBe('HOOK-1');
});

it('acknowledges a repeated webhook without processing it again', function () {
    configureNpi();
    hookPayment('HOOK-2', 'npi');

    postNpi('HOOK-2')->assertOk();
    Transaction::reference('HOOK-2')->update(['status' => 'pending']);
    postNpi('HOOK-2')->assertOk()->assertJson(['status' => 'completed']);

    expect(Webhook::count())->toBe(1)->and(hookStatus('HOOK-2'))->toBe(PaymentStatus::Pending);
});

it('processes a repeat when the first delivery failed', function () {
    configureNpi();
    hookPayment('HOOK-3', 'esewa');
    postNpi('HOOK-3')->assertStatus(422);
    Transaction::reference('HOOK-3')->update(['driver' => 'npi']);

    postNpi('HOOK-3')->assertOk();

    expect(hookStatus('HOOK-3'))->toBe(PaymentStatus::Completed)->and(Webhook::sole()->status)->toBe('completed');
});

it('replays a stored webhook, including its header signature', function () {
    configureNpi();
    hookPayment('HOOK-4', 'esewa');
    postNpi('HOOK-4');
    Transaction::reference('HOOK-4')->update(['driver' => 'npi']);

    $this->artisan('epay:webhook-replay', ['--failed' => true])->assertSuccessful();

    expect(hookStatus('HOOK-4'))->toBe(PaymentStatus::Completed)->and(Webhook::sole()->status)->toBe('completed');
});

it('reports a replay that fails again', function () {
    configureNpi();
    hookPayment('HOOK-5', 'esewa');
    postNpi('HOOK-5');

    $this->artisan('epay:webhook-replay', ['id' => [Webhook::sole()->id]])->assertFailed();
});

it('does not store webhook signatures or credentials in plain text', function () {
    configureNpi();
    hookPayment('HOOK-6', 'npi');

    postNpi('HOOK-6', ['PHP_AUTH_USER' => 'u', 'PHP_AUTH_PW' => 'plain-password', 'HTTP_COOKIE' => 'session=abc']);

    $headers = DB::table('epay_webhooks')->value('headers');
    expect(json_decode($headers))->not->toBeNull()
        ->and($headers)->not->toContain('plain-password')->not->toContain(base64_encode('u:plain-password'))->not->toContain('abc');
});

it('keeps two form webhooks with different fields apart', function () {
    test()->configureDriver('nicasia', ['access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 'secret', 'mode' => 'sandbox']);
    hookPayment('HOOK-7A', 'nicasia');
    hookPayment('HOOK-7B', 'nicasia');

    $this->post('/epay/webhook/nicasia', signedCardWebhookFor('HOOK-7A'))->assertOk();
    $this->post('/epay/webhook/nicasia', signedCardWebhookFor('HOOK-7B'))->assertOk();

    expect(hookStatus('HOOK-7A'))->toBe(PaymentStatus::Completed)->and(hookStatus('HOOK-7B'))->toBe(PaymentStatus::Completed);
});

function signedCardWebhookFor(string $reference): array
{
    $f = ['req_reference_number' => $reference, 'decision' => 'ACCEPT', 'reason_code' => '100', 'transaction_id' => 'T1', 'req_amount' => '100.00', 'auth_amount' => '100.00', 'req_currency' => 'NPR', 'signed_date_time' => gmdate('Y-m-d\TH:i:s\Z')];
    $f['signed_field_names'] = implode(',', [...array_keys($f), 'signed_field_names']);
    $message = implode(',', array_map(fn ($name) => "{$name}={$f[$name]}", explode(',', $f['signed_field_names'])));

    return $f + ['signature' => base64_encode(hash_hmac('sha256', $message, 'secret', true))];
}

// ---------------------------------------------------------------- queue

it('verifies a header-signed webhook when it is processed on a queue', function () {
    configureNpi();
    config(['epay.webhooks.queue' => 'hooks']);
    hookPayment('HOOK-8', 'npi');
    Queue::fake();

    postNpi('HOOK-8')->assertOk()->assertJson(['status' => 'queued']);
    expect(hookStatus('HOOK-8'))->toBe(PaymentStatus::Pending);
    app()->call([Queue::pushed(ProcessWebhook::class)->sole(), 'handle']);

    expect(hookStatus('HOOK-8'))->toBe(PaymentStatus::Completed)->and(Webhook::sole()->status)->toBe('completed');
    Http::fake();
    Http::assertNothingSent();
});

it('answers inline when the provider expects a signed reply, even with a queue set', function () {
    config(['epay.webhooks.queue' => 'hooks']);
    Queue::fake();
    test()->configureDriver('nepalpayqr', nepalPayHookConfig());
    hookPayment('HOOK-9', 'nepalpayqr', 'TRACE-1');

    $this->postJson('/epay/webhook/nepalpayqr', nepalPayHook('HOOK-9'))->assertOk()->assertJsonStructure(['signature']);

    Queue::assertNotPushed(ProcessWebhook::class);
    expect(hookStatus('HOOK-9'))->toBe(PaymentStatus::Completed);
});

function nepalPayHookConfig(array $overrides = []): array
{
    return array_merge([
        'mode' => 'sandbox', 'acquirer_id' => '1', 'merchant_id' => 'M', 'merchant_name' => 'N', 'merchant_category_code' => '1', 'merchant_city' => 'K',
        'merchant_postal_code' => '1', 'store_label' => 'S', 'user_id' => 'U', 'api_username' => 'A', 'api_password' => 'P',
        'webhook_username' => null, 'webhook_password' => null,
        'pfx_path' => BANK_CERTS.'/test.pfx', 'pfx_password' => 'test1234', 'nchl_public_cert' => BANK_CERTS.'/test.cert.pem',
    ], $overrides);
}

function nepalPayHook(string $reference): array
{
    $p = ['merchantBillNo' => $reference, 'merchantId' => 'M', 'merchantName' => 'N', 'paymentRef' => 'R', 'channel' => 'WEB', 'payerMobile' => '9800000000', 'sessionNo' => '1', 'status' => 'SUCCESS', 'txnAmount' => '100.00', 'validationTraceId' => 'TRACE-1'];

    return $p + ['signature' => bankSign(NepalPayQrDriver::webhookMessage($p))];
}

// ---------------------------------------------------------------- IP allowlist

it('accepts an unsigned webhook only from an allowlisted address, and still asks the provider', function (string $ip, array $allowed, int $http) {
    config(['epay.webhooks.ip_allowlist' => $allowed]);
    test()->configureDriver('nepalpayqr', nepalPayHookConfig(['nchl_public_cert' => null]));
    hookPayment('HOOK-10', 'nepalpayqr', 'TRACE-STORED');
    Http::fake(['*' => Http::response(['responseCode' => '000', 'responseBody' => []])]);

    $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/epay/webhook/nepalpayqr', nepalPayHook('HOOK-10'))->assertStatus($http);

    expect(hookStatus('HOOK-10'))->toBe(PaymentStatus::Pending); // the report shows no payment
    $http === 200
        ? Http::assertSent(fn (ClientRequest $r) => $r['validationTraceId'] === 'TRACE-STORED')
        : Http::assertNothingSent();
})->with([
    'listed IPv4' => ['10.1.2.3', ['10.1.0.0/16'], 200],
    'listed IPv6' => ['2001:db8::5', ['2001:db8::/32'], 200],
    'unlisted' => ['10.2.0.1', ['10.1.0.0/16', '2001:db8::/32'], 401],
    'no list' => ['10.1.2.3', [], 401],
]);

it('never lets the allowlist excuse a bad signature', function () {
    configureNpi();
    config(['epay.webhooks.ip_allowlist' => ['127.0.0.1']]);
    hookPayment('HOOK-11', 'npi');

    postNpi('HOOK-11', ['HTTP_X_NCHL_SIGNATURE' => 'bm90LXZhbGlk'], sign: false)->assertStatus(401);
});

// ---------------------------------------------------------------- provider-side refunds

function refundedResult(string $reference, PaymentStatus $status, ?int $rupees = 100, bool $verified = true): PaymentResult
{
    return new PaymentResult($status, Provider::Fake, $reference, 'REFUND-TXN', $rupees === null ? null : Money::rupees($rupees), verified: $verified);
}

function completedHookPayment(string $reference): void
{
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'fake');
    FakeDriver::settle($reference, PaymentStatus::Completed);
    EPay::confirm($reference);
}

it('records a full refund reported by the provider', function () {
    Event::fake([RefundProcessed::class]);
    completedHookPayment('HOOK-20');
    EPay::refund('HOOK-20', Money::rupees(30));

    EPay::recorder()->recordResult(refundedResult('HOOK-20', PaymentStatus::Refunded), 'fake');
    EPay::recorder()->recordResult(refundedResult('HOOK-20', PaymentStatus::Refunded), 'fake');

    $tx = Transaction::reference('HOOK-20')->first();
    expect($tx->status)->toBe(PaymentStatus::Refunded)
        ->and($tx->refunded_amount)->toBe(10000)
        ->and($tx->provider_reference)->toBe('FAKE-HOOK-20')
        ->and(Refund::where('status', 'completed')->pluck('amount')->all())->toBe([3000, 7000]);
    Event::assertDispatchedTimes(RefundProcessed::class, 2);
});

it('settles an unknown refund when the provider reports a full refund', function () {
    completedHookPayment('HOOK-21');
    $refund = Refund::create(['transaction_id' => Transaction::first()->id, 'amount' => 10000, 'currency' => 'NPR', 'status' => RefundStatus::Unknown]);

    EPay::recorder()->recordResult(refundedResult('HOOK-21', PaymentStatus::Refunded), 'fake');

    expect($refund->fresh()->status)->toBe(RefundStatus::Completed)
        ->and(Refund::count())->toBe(1)
        ->and(Transaction::first()->refunded_amount)->toBe(10000);
});

it('flags a partial refund whose amount the provider does not report', function (PaymentStatus $reported, ?int $rupees) {
    completedHookPayment('HOOK-22');

    EPay::recorder()->recordResult(refundedResult('HOOK-22', $reported, $rupees), 'fake');

    $tx = Transaction::reference('HOOK-22')->first();
    expect($tx->status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and($tx->meta['refund_amount_unknown'])->toBeTrue()
        ->and(Refund::count())->toBe(0);
    expect(fn () => EPay::refund('HOOK-22'))->toThrow(EPayException::class, 'recordManualRefund');

    EPay::recordManualRefund('HOOK-22', Money::rupees(40));
    expect($tx->fresh()->refunded_amount)->toBe(4000)->and($tx->fresh()->meta)->not->toHaveKey('refund_amount_unknown');
})->with(['partial status' => [PaymentStatus::PartiallyRefunded, 100], 'refund of a smaller amount' => [PaymentStatus::Refunded, 40]]);

it('does not flag a partial refund the package made itself', function () {
    completedHookPayment('HOOK-23');
    EPay::refund('HOOK-23', Money::rupees(40));

    EPay::recorder()->recordResult(refundedResult('HOOK-23', PaymentStatus::PartiallyRefunded), 'fake');

    expect(Transaction::first()->meta ?? [])->not->toHaveKey('refund_amount_unknown')->and(Transaction::first()->refunded_amount)->toBe(4000);
});

it('ignores an unverified refund report', function () {
    completedHookPayment('HOOK-24');

    EPay::recorder()->recordResult(refundedResult('HOOK-24', PaymentStatus::Refunded, verified: false), 'fake');

    expect(hookStatus('HOOK-24'))->toBe(PaymentStatus::Completed);
});

it('shows the current provider answer in epay:status and records a refund it finds', function () {
    completedHookPayment('HOOK-25');
    FakeDriver::settle('HOOK-25', PaymentStatus::Refunded);

    $this->artisan('epay:status', ['reference' => 'HOOK-25'])->expectsOutputToContain('Provider status: refunded')->assertSuccessful();

    expect(Transaction::first()->refunded_amount)->toBe(10000);
});

it('writes refunds to the status history', function () {
    completedHookPayment('HOOK-26');
    EPay::refund('HOOK-26', Money::rupees(40));
    EPay::recordManualRefund('HOOK-26');

    expect(DB::table('epay_status_history')->orderBy('id')->get()->map(fn ($r) => "{$r->from_status}>{$r->to_status}:{$r->source}")->all())
        ->toBe(['initiated>completed:manual', 'completed>partially_refunded:refund', 'partially_refunded>refunded:manual']);
});

// ---------------------------------------------------------------- retention

function oldPayment(string $reference, int $days): Transaction
{
    completedHookPayment($reference);
    $tx = Transaction::reference($reference)->first();
    $tx->forceFill([
        'created_at' => now()->subDays($days), 'customer' => ['name' => 'Ram'], 'request_payload' => ['a' => 1], 'verify_payload' => ['a' => 1],
        'meta' => ['order' => 7, 'customer_phone' => '9800000000', 'nested' => ['email' => 'a@b.c'], 'amount_unverified' => true, 'qr' => 'EMV'],
    ])->save();
    Refund::forceCreate(['transaction_id' => $tx->id, 'amount' => 1, 'currency' => 'NPR', 'status' => 'completed', 'response_payload' => ['a' => 1], 'created_at' => now()->subDays($days)]);
    Webhook::forceCreate(['dedup_key' => $reference, 'driver' => 'fake', 'reference' => $reference, 'raw_body' => '{"payerMobile":"98"}', 'headers' => ['x' => 'y'], 'status' => 'completed', 'response_payload' => ['ok' => true], 'created_at' => now()->subDays($days)]);

    return $tx;
}

it('prunes by the configured retention and keeps the financial record', function () {
    config(['epay.retention.days' => 30]);
    $old = oldPayment('KEEP-1', 60);
    $new = oldPayment('KEEP-2', 10);

    $this->artisan('epay:prune')->assertSuccessful();

    $old->refresh();
    expect($old->customer)->toBeNull()->and($old->request_payload)->toBeNull()->and($old->verify_payload)->toBeNull()
        ->and($old->amount)->toBe(10000)->and($old->status)->toBe(PaymentStatus::Completed)
        ->and($old->meta)->toEqual(['order' => 7, 'customer_phone' => '[redacted]', 'nested' => ['email' => '[redacted]'], 'amount_unverified' => true])
        ->and($old->refunds()->first()->response_payload)->toBeNull();
    $hook = Webhook::where('reference', 'KEEP-1')->first();
    expect($hook->raw_body)->toBe('')->and($hook->headers)->toBeNull()->and($hook->status)->toBe('completed');
    expect($new->fresh()->customer)->toEqual(['name' => 'Ram'])->and(Webhook::where('reference', 'KEEP-2')->first()->raw_body)->toContain('98');
});

it('lets --days override the configured retention', function () {
    config(['epay.retention.days' => 365]);
    $tx = oldPayment('KEEP-3', 60);

    $this->artisan('epay:prune', ['--days' => 30])->assertSuccessful();

    expect($tx->fresh()->customer)->toBeNull();
});

it('rejects a retention period that would erase current payments', function (string $days) {
    $tx = oldPayment('KEEP-4', 0);

    $this->artisan('epay:prune', ['--days' => $days])->assertFailed();

    expect($tx->fresh()->customer)->not->toBeNull();
})->with(['0', '-5', 'abc']);

it('refuses to replay a pruned webhook', function () {
    oldPayment('KEEP-5', 60);
    Artisan::call('epay:prune', ['--days' => 30]);

    $this->artisan('epay:webhook-replay', ['id' => [Webhook::sole()->id]])->assertFailed()->expectsOutputToContain('pruned');
});

// ---------------------------------------------------------------- encryption

it('stores encrypted columns as valid JSON and reads them back', function () {
    config(['epay.retention.encrypt_customer_payloads' => true]);
    $tx = oldPayment('ENC-1', 0);

    $row = DB::table('epay_transactions')->first();
    foreach (['customer', 'meta', 'request_payload', 'verify_payload'] as $column) {
        expect(json_decode($row->{$column}))->toBeString()->not->toContain('Ram');
    }
    expect(DB::table('epay_webhooks')->value('raw_body'))->not->toContain('payerMobile')
        ->and(json_decode(DB::table('epay_refunds')->value('response_payload')))->toBeString();
    expect($tx->fresh()->customer)->toBe(['name' => 'Ram'])->and(Webhook::sole()->raw_body)->toBe('{"payerMobile":"98"}');
});

it('still reads existing rows after encryption is switched on or off', function (bool $first, bool $then) {
    config(['epay.retention.encrypt_customer_payloads' => $first]);
    $tx = oldPayment('ENC-2', 0);
    config(['epay.retention.encrypt_customer_payloads' => $then]);

    expect($tx->fresh()->customer)->toBe(['name' => 'Ram'])->and(Webhook::sole()->raw_body)->toBe('{"payerMobile":"98"}');
})->with(['switched on' => [false, true], 'switched off' => [true, false]]);

// ---------------------------------------------------------------- separate connection

it('locks and records history on the configured connection', function () {
    config(['database.connections.payments' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'epay.persistence.connection' => 'payments']);
    $migration = require __DIR__.'/../../database/migrations/2024_01_01_000000_create_epay_transactions_table.php';
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('payments');
    $migration->up();
    DB::setDefaultConnection($default);
    $levels = [];
    Transaction::updating(function (Transaction $tx) use (&$levels) {
        if ($tx->isDirty('status')) {
            $levels[] = DB::connection('payments')->transactionLevel();
        }
    });

    completedHookPayment('CONN-1');
    EPay::refund('CONN-1');

    expect(min($levels))->toBeGreaterThan(0)
        ->and(DB::connection('payments')->table('epay_status_history')->count())->toBe(2)
        ->and(DB::table('epay_status_history')->count())->toBe(0);
});

it('keeps a refund that a status check settled while the request was running', function (int $httpStatus) {
    Event::fake([RefundProcessed::class]);
    test()->configureDriver('khalti', ['secret_key' => 'k', 'mode' => 'sandbox']);
    Http::fake([
        '*initiate/' => Http::response(['pidx' => 'P', 'payment_url' => 'https://pay.test']),
        '*lookup/' => Http::response(['pidx' => 'P', 'total_amount' => 10000, 'status' => 'Completed', 'transaction_id' => 'T']),
        '*refund/' => function () use ($httpStatus) {
            EPay::recorder()->recordResult(new PaymentResult(PaymentStatus::Refunded, Provider::Khalti, 'RACE-1', verified: true), 'khalti', 'recheck');

            return Http::response(['detail' => 'x'], $httpStatus);
        },
    ]);
    EPay::checkout(PaymentRequest::make(Money::rupees(100), 'RACE-1'), 'khalti');
    EPay::confirm('RACE-1');

    try {
        EPay::refund('RACE-1');
    } catch (GatewayException) {
    }

    expect(Refund::sole()->status)->toBe(RefundStatus::Completed)
        ->and(Transaction::sole()->status)->toBe(PaymentStatus::Refunded)
        ->and(Transaction::sole()->refunded_amount)->toBe(10000);
    Event::assertDispatchedTimes(RefundProcessed::class, 1);
})->with([200, 500, 400]);
