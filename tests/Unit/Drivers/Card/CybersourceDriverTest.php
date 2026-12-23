<?php

use Anil\EPay\Drivers\Card\CybersourceDriver;
use Anil\EPay\DTO\Customer;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\CybersourceSigner;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

const CS_SECRET = 'secret';

/** Known vector: initiate() fields below (locale en-us, three override URLs), signed_date_time 2026-01-01T12:00:00Z, secret "secret". */
const CS_INITIATE_SIGNATURE = 'T1BS06M74wPvVp39iwUO+wj2LdhjQbUwnP4tygBgEKI=';

function cybersource(string $instance = 'nicasia', array $extra = []): CybersourceDriver
{
    test()->configureDriver($instance, array_merge([
        'access_key' => 'ak',
        'profile_id' => 'pid',
        'secret_key' => CS_SECRET,
    ], $extra));

    return app(EPayManager::class)->driver($instance);
}

function csRequest(): PaymentRequest
{
    return new PaymentRequest(
        amount: Money::rupees(100),
        reference: 'ORDER-1',
        description: 'Test order',
        customer: new Customer(name: 'Ram Bahadur Shrestha', email: 'ram@example.com', phone: '9800000000', address: 'Baneshwor', city: 'Kathmandu', country: 'NP'),
        meta: ['transaction_uuid' => 'ORDER-1-abcd1234'],
    );
}

function csCallback(array $overrides = [], string $secret = CS_SECRET): array
{
    $payload = array_merge(jsonFixture('card/cybersource/callback_accept.json'), $overrides);
    $payload['signature'] = (new CybersourceSigner($secret))->sign($payload);

    return $payload;
}

beforeEach(fn () => Carbon::setTestNow('2026-01-01 12:00:00', 'UTC'));
afterEach(fn () => Carbon::setTestNow());

// ------------------------------------------------------------------ resolution / config

it('resolves bank instances from config with their own acquirer', function () {
    $nicasia = cybersource('nicasia', ['access_key' => 'ak-nic', 'profile_id' => 'pid-nic']);
    $hbl = cybersource('hbl', ['access_key' => 'ak-hbl', 'profile_id' => 'pid-hbl']);

    expect($nicasia)->toBeInstanceOf(CybersourceDriver::class)
        ->and($hbl)->toBeInstanceOf(CybersourceDriver::class)
        ->and($nicasia)->not->toBe($hbl)
        ->and($nicasia->name())->toBe(Provider::Cybersource)
        ->and($nicasia->acquirer())->toBe('NIC Asia Bank')
        ->and($hbl->acquirer())->toBe('Himalayan Bank')
        ->and($nicasia->initiate(csRequest())->fields['profile_id'])->toBe('pid-nic')
        ->and($hbl->initiate(csRequest())->fields['profile_id'])->toBe('pid-hbl')
        ->and($hbl->initiate(csRequest())->meta['acquirer'])->toBe('Himalayan Bank');
});

it('throws ConfigurationException when credentials are missing', function () {
    test()->configureDriver('nabil', ['access_key' => 'ak', 'profile_id' => null, 'secret_key' => null]);
    app(EPayManager::class)->driver('nabil');
})->throws(ConfigurationException::class, 'profile_id, secret_key');

it('lists required config', function () {
    expect(cybersource()->requiredConfig())->toBe(['access_key', 'profile_id', 'secret_key']);
});

// ------------------------------------------------------------------ initiate

it('builds a signed hosted-checkout POST', function () {
    $redirect = cybersource()->initiate(csRequest());
    $f = $redirect->fields;

    expect($redirect->method)->toBe('POST')
        ->and($redirect->url)->toBe('https://testsecureacceptance.cybersource.com/pay')
        ->and($redirect->reference)->toBe('ORDER-1')
        ->and($redirect->providerReference)->toBe('ORDER-1-abcd1234')
        ->and($redirect->meta)->toBe(['transaction_uuid' => 'ORDER-1-abcd1234', 'acquirer' => 'NIC Asia Bank'])
        ->and($f['access_key'])->toBe('ak')
        ->and($f['profile_id'])->toBe('pid')
        ->and($f['transaction_uuid'])->toBe('ORDER-1-abcd1234')
        ->and($f['signed_date_time'])->toBe('2026-01-01T12:00:00Z')
        ->and($f['locale'])->toBe('en-us')
        ->and($f['transaction_type'])->toBe('sale')
        ->and($f['reference_number'])->toBe('ORDER-1')
        ->and($f['amount'])->toBe('100.00')
        ->and($f['currency'])->toBe('NPR')
        ->and($f['bill_to_forename'])->toBe('Ram')
        ->and($f['bill_to_surname'])->toBe('Bahadur Shrestha')
        ->and($f['bill_to_email'])->toBe('ram@example.com')
        ->and($f['bill_to_phone'])->toBe('9800000000')
        ->and($f['bill_to_address_line1'])->toBe('Baneshwor')
        ->and($f['bill_to_address_city'])->toBe('Kathmandu')
        ->and($f['bill_to_address_country'])->toBe('NP')
        ->and($f['override_custom_receipt_page'])->toBe('https://shop.test/epay/callback/nicasia')
        ->and($f['override_custom_cancel_page'])->toBe('https://shop.test/epay/cancel/nicasia')
        ->and($f['override_backoffice_post_url'])->toBe('https://shop.test/epay/webhook/nicasia')
        ->and($f['unsigned_field_names'])->toBe('');

    // Every field except the signature is signed, and the list names itself.
    $signed = explode(',', $f['signed_field_names']);
    expect($signed)->toBe(array_values(array_diff(array_keys($f), ['signature'])))
        ->and($signed)->toContain('signed_field_names', 'unsigned_field_names');
});

it('signs the form as base64(HMAC-SHA256("k=v,k=v" in signed_field_names order))', function () {
    $f = cybersource()->initiate(csRequest())->fields;

    $pairs = [];
    foreach (explode(',', $f['signed_field_names']) as $name) {
        $pairs[] = $name.'='.$f[$name];
    }
    $expected = base64_encode(hash_hmac('sha256', implode(',', $pairs), CS_SECRET, true));

    expect($f['signature'])->toBe($expected)
        ->and($f['signature'])->toBe(CS_INITIATE_SIGNATURE)
        ->and((new CybersourceSigner(CS_SECRET))->verify($f))->toBeTrue();
});

it('generates a unique transaction_uuid from the reference when none is pinned', function () {
    $d = cybersource();
    $a = $d->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-9'));
    $b = $d->initiate(PaymentRequest::make(Money::rupees(10), 'ORDER-9'));

    expect($a->fields['transaction_uuid'])->toStartWith('ORDER-9-')
        ->and(strlen($a->fields['transaction_uuid']))->toBe(strlen('ORDER-9-') + 8)
        ->and($a->fields['transaction_uuid'])->not->toBe($b->fields['transaction_uuid'])
        ->and($a->meta['transaction_uuid'])->toBe($a->fields['transaction_uuid']);
});

it('omits bill_to fields without a customer and honours URL overrides', function () {
    $f = cybersource()->initiate(new PaymentRequest(Money::rupees(55.5), 'ORDER-2', successUrl: 'https://shop.test/ok', failureUrl: 'https://shop.test/ko'))->fields;

    expect(array_filter(array_keys($f), fn ($k) => str_starts_with($k, 'bill_to_')))->toBe([])
        ->and($f['amount'])->toBe('55.50')
        ->and($f['override_custom_receipt_page'])->toBe('https://shop.test/ok')
        ->and($f['override_custom_cancel_page'])->toBe('https://shop.test/ko');
});

it('uses the live hosted checkout URL in live mode', function () {
    expect(cybersource('nicasia', ['mode' => 'live'])->initiate(csRequest())->url)
        ->toBe('https://secureacceptance.cybersource.com/pay');
});

// ------------------------------------------------------------------ callback

it('accepts a correctly signed ACCEPT callback as a verified completed payment', function () {
    $payload = jsonFixture('card/cybersource/callback_accept.json');
    $result = cybersource()->handleCallback($payload);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->provider)->toBe(Provider::Cybersource)
        ->and($result->reference)->toBe('ORDER-1')
        ->and($result->providerReference)->toBe('7390000000000000000001')
        ->and($result->amount->paisa)->toBe(10000)
        ->and($result->paidAt?->toIso8601ZuluString())->toBe('2026-01-01T12:00:05Z')
        ->and($result->meta['acquirer'])->toBe('NIC Asia Bank')
        ->and($result->meta['reason_code'])->toBe('100')
        ->and($result->meta['decision'])->toBe('ACCEPT')
        ->and($result->meta['card_number'])->toBe('xxxxxxxxxxxx1111')
        ->and($result->raw['acquirer'])->toBe('NIC Asia Bank')
        ->and($result->raw['decision'])->toBe('ACCEPT');
});

it('rejects a tampered callback', function () {
    $payload = jsonFixture('card/cybersource/callback_accept.json');
    $payload['auth_amount'] = '1.00';

    cybersource()->handleCallback($payload);
})->throws(InvalidSignatureException::class);

it('rejects a callback signed with another secret', function () {
    cybersource()->handleCallback(csCallback(secret: 'other'));
})->throws(InvalidSignatureException::class);

it('rejects a callback without a signature', function () {
    $payload = jsonFixture('card/cybersource/callback_accept.json');
    unset($payload['signature']);
    cybersource()->handleCallback($payload);
})->throws(InvalidSignatureException::class);

it('maps every decision', function (string $decision, string $reasonCode, PaymentStatus $expected) {
    $result = cybersource()->handleCallback(csCallback(['decision' => $decision, 'reason_code' => $reasonCode]));

    expect($result->status)->toBe($expected)
        ->and($result->meta['reason_code'])->toBe($reasonCode)
        ->and($result->paidAt)->toBe($expected === PaymentStatus::Completed ? $result->paidAt : null);
})->with([
    'ACCEPT' => ['ACCEPT', '100', PaymentStatus::Completed],
    'REVIEW' => ['REVIEW', '520', PaymentStatus::Pending],
    'REVIEW AVS' => ['REVIEW', '200', PaymentStatus::Pending],
    'DECLINE' => ['DECLINE', '203', PaymentStatus::Failed],
    'DECLINE 3DS failed' => ['DECLINE', '476', PaymentStatus::Failed],
    'DECLINE SCA' => ['DECLINE', '478', PaymentStatus::Failed],
    'DECLINE profile' => ['DECLINE', '481', PaymentStatus::Failed],
    'ERROR' => ['ERROR', '150', PaymentStatus::Failed],
    'ERROR duplicate' => ['ERROR', '104', PaymentStatus::Failed],
    'CANCEL' => ['CANCEL', '', PaymentStatus::Cancelled],
    'lowercase accept' => ['accept', '100', PaymentStatus::Completed],
    'unknown' => ['WHATEVER', '', PaymentStatus::Ambiguous],
]);

it('extracts the merchant reference from a callback', function () {
    $d = cybersource();
    expect($d->referenceFromCallback(['req_reference_number' => 'ORDER-7']))->toBe('ORDER-7')
        ->and($d->referenceFromCallback(['reference_number' => 'ORDER-8']))->toBe('ORDER-8')
        ->and($d->referenceFromCallback([]))->toBeNull();
});

// ------------------------------------------------------------------ verify via signed callback

it('verifies from the signed callback in context', function () {
    $result = cybersource()->verify('ORDER-1', Money::rupees(100), ['callback' => jsonFixture('card/cybersource/callback_accept.json')]);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->meta['source'])->toBe('callback');
    Http::assertNothingSent();
});

it('throws AmountMismatchException when the signed callback amount differs', function () {
    cybersource()->verify('ORDER-1', Money::rupees(999), ['callback' => jsonFixture('card/cybersource/callback_accept.json')]);
})->throws(AmountMismatchException::class);

it('does not assert the amount on a non-completed callback', function () {
    $result = cybersource()->verify('ORDER-1', Money::rupees(999), ['callback' => csCallback(['decision' => 'DECLINE', 'reason_code' => '203'])]);
    expect($result->status)->toBe(PaymentStatus::Failed)->and($result->verified)->toBeTrue();
});

it('throws InvalidSignatureException for a tampered callback in context when no REST creds exist', function () {
    cybersource()->verify('ORDER-1', null, ['callback' => csCallback(secret: 'other')]);
})->throws(InvalidSignatureException::class);

it('throws GatewayException without callback or REST credentials', function () {
    cybersource()->verify('ORDER-1');
})->throws(GatewayException::class, 'Cybersource verify requires the signed callback payload or REST API credentials');

// ------------------------------------------------------------------ verify via REST Transaction Search

function cybersourceRest(array $extra = []): CybersourceDriver
{
    return cybersource('nicasia', array_merge([
        'merchant_id' => 'mid',
        'rest_key_id' => 'kid-1234',
        'rest_shared_secret' => base64_encode('shared-secret'),
        'rest_auth' => 'http_signature',
    ], $extra));
}

it('verifies through the Transaction Search REST API with HTTP-signature auth', function () {
    Http::fake(['apitest.cybersource.com/tss/v2/searches' => Http::response(jsonFixture('card/cybersource/tss_search_found.json'))]);

    $result = cybersourceRest()->verify('ORDER-1', Money::rupees(100));

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->providerReference)->toBe('7390000000000000000001')
        ->and($result->amount->paisa)->toBe(10000)
        ->and($result->paidAt?->toIso8601ZuluString())->toBe('2026-01-01T12:00:05Z')
        ->and($result->meta['source'])->toBe('rest')
        ->and($result->meta['acquirer'])->toBe('NIC Asia Bank')
        ->and($result->meta['card_suffix'])->toBe('1111');

    Http::assertSent(function ($request) {
        $sig = $request->header('Signature')[0] ?? '';
        $body = $request->body();
        $expectedDigest = 'SHA-256='.base64_encode(hash('sha256', $body, true));
        $date = $request->header('Date')[0] ?? '';

        // Recompute the signature exactly as Cybersource would.
        $signing = implode("\n", [
            'host: apitest.cybersource.com',
            "date: {$date}",
            'request-target: post /tss/v2/searches',
            "digest: {$expectedDigest}",
            'v-c-merchant-id: mid',
        ]);
        $expectedSig = base64_encode(hash_hmac('sha256', $signing, 'shared-secret', true));

        return $request->url() === 'https://apitest.cybersource.com/tss/v2/searches'
            && $request->method() === 'POST'
            && $request->isJson()
            && json_decode($body, true)['query'] === 'clientReferenceInformation.code:ORDER-1'
            && $request->header('v-c-merchant-id')[0] === 'mid'
            && $request->header('Host')[0] === 'apitest.cybersource.com'
            && $request->header('Digest')[0] === $expectedDigest
            && preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/', $date) === 1
            && $sig === 'keyid="kid-1234", algorithm="HmacSHA256", headers="host date request-target digest v-c-merchant-id", signature="'.$expectedSig.'"';
    });
});

it('prefers the signed callback over REST when both are available', function () {
    Http::fake();
    $result = cybersourceRest()->verify('ORDER-1', Money::rupees(100), ['callback' => jsonFixture('card/cybersource/callback_accept.json')]);
    expect($result->meta['source'])->toBe('callback');
    Http::assertNothingSent();
});

it('falls back to REST when the callback in context is tampered', function () {
    Http::fake(['apitest.cybersource.com/*' => Http::response(jsonFixture('card/cybersource/tss_search_found.json'))]);
    $result = cybersourceRest()->verify('ORDER-1', null, ['callback' => csCallback(secret: 'other')]);
    expect($result->meta['source'])->toBe('rest')->and($result->status)->toBe(PaymentStatus::Completed);
});

it('throws AmountMismatchException when REST reports a different amount', function () {
    Http::fake(['apitest.cybersource.com/*' => Http::response(jsonFixture('card/cybersource/tss_search_found.json'))]);
    cybersourceRest()->verify('ORDER-1', Money::rupees(250));
})->throws(AmountMismatchException::class);

it('returns NotFound when REST search has no summaries', function () {
    Http::fake(['apitest.cybersource.com/*' => Http::response(jsonFixture('card/cybersource/tss_search_empty.json'))]);
    $result = cybersourceRest()->verify('ORDER-404');
    expect($result->status)->toBe(PaymentStatus::NotFound)->and($result->verified)->toBeTrue();
});

it('maps a voided sale to Cancelled', function () {
    Http::fake(['apitest.cybersource.com/*' => Http::response(jsonFixture('card/cybersource/tss_search_voided.json'))]);
    expect(cybersourceRest()->verify('ORDER-1')->status)->toBe(PaymentStatus::Cancelled);
});

it('maps REST reason codes', function (string $reasonCode, string $rFlag, PaymentStatus $expected) {
    $fx = jsonFixture('card/cybersource/tss_search_found.json');
    $fx['_embedded']['transactionSummaries'][0]['applicationInformation']['reasonCode'] = $reasonCode;
    $fx['_embedded']['transactionSummaries'][0]['applicationInformation']['rFlag'] = $rFlag;
    $fx['_embedded']['transactionSummaries'][0]['applicationInformation']['rCode'] = $reasonCode === '100' ? '1' : '0';
    Http::fake(['apitest.cybersource.com/*' => Http::response($fx)]);

    expect(cybersourceRest()->verify('ORDER-1')->status)->toBe($expected);
})->with([
    'success' => ['100', 'SOK', PaymentStatus::Completed],
    'review' => ['480', 'DREVIEW', PaymentStatus::Pending],
    '3ds challenge' => ['475', 'DAUTHENTICATE', PaymentStatus::Pending],
    'declined' => ['203', 'DCARDREFUSED', PaymentStatus::Failed],
    'rejected' => ['481', 'DREJECT', PaymentStatus::Failed],
]);

it('throws GatewayException on a REST error response', function () {
    Http::fake(['apitest.cybersource.com/*' => Http::response(['response' => ['rmsg' => 'Authentication Failed'], 'reason' => 'AUTHENTICATION_FAILURE', 'message' => 'Authentication Failed'], 401)]);
    cybersourceRest()->verify('ORDER-1');
})->throws(GatewayException::class, 'Authentication Failed');

it('uses the live REST host in live mode', function () {
    Http::fake(['api.cybersource.com/*' => Http::response(jsonFixture('card/cybersource/tss_search_found.json'))]);
    cybersourceRest(['mode' => 'live'])->verify('ORDER-1');
    Http::assertSent(fn ($r) => $r->url() === 'https://api.cybersource.com/tss/v2/searches' && $r->header('Host')[0] === 'api.cybersource.com');
});

it('status() delegates to verify without amount assertion', function () {
    Http::fake(['apitest.cybersource.com/*' => Http::response(jsonFixture('card/cybersource/tss_search_found.json'))]);
    expect(cybersourceRest()->status('ORDER-1')->status)->toBe(PaymentStatus::Completed);
});

// ------------------------------------------------------------------ webhook (Merchant POST URL)

it('advertises webhook support and refund support only with REST credentials', function () {
    expect(cybersource()->supports(Capability::Webhook))->toBeTrue()
        ->and(cybersource()->supports(Capability::Refund))->toBeFalse()
        ->and(cybersourceRest()->supports(Capability::Refund))->toBeTrue()
        ->and(cybersourceRest()->supports(Capability::PartialRefund))->toBeTrue();
});

it('lets config override or drop the Merchant POST URL', function () {
    expect(cybersource('nicasia', ['webhook_url' => 'https://shop.test/hooks/cs'])->initiate(csRequest())->fields['override_backoffice_post_url'])
        ->toBe('https://shop.test/hooks/cs')
        ->and(cybersource('nicasia', ['webhook_url' => false])->initiate(csRequest())->fields)
        ->not->toHaveKey('override_backoffice_post_url');
});

it('verifies and handles a signed Merchant POST notification', function () {
    $payload = csCallback(['card_type_name' => 'Visa']);
    $request = Request::create('/epay/webhook/nicasia', 'POST', $payload);
    $driver = cybersource();

    expect($driver->verifyWebhookSignature($request))->toBeTrue();

    $result = $driver->handleWebhook($request);
    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->verified)->toBeTrue()
        ->and($result->meta['source'])->toBe('webhook')
        ->and($result->meta['card_type_name'])->toBe('Visa')
        ->and($result->providerReference)->toBe('7390000000000000000001');
});

it('rejects a tampered Merchant POST notification', function () {
    $payload = csCallback();
    $payload['decision'] = 'ACCEPT';
    $payload['auth_amount'] = '1.00';
    $request = Request::create('/epay/webhook/nicasia', 'POST', $payload);

    expect(cybersource()->verifyWebhookSignature($request))->toBeFalse();
    cybersource()->handleWebhook($request);
})->throws(InvalidSignatureException::class);

it('derives card_type_name from the req_card_type code', function () {
    expect(cybersource()->handleCallback(csCallback(['req_card_type' => '002']))->meta['card_type_name'])->toBe('Mastercard')
        ->and(cybersource()->handleCallback(csCallback(['req_card_type' => '062']))->meta['card_type_name'])->toBe('China UnionPay')
        ->and(cybersourceRest()->verify('ORDER-1', null, ['callback' => csCallback(['req_card_type' => '999'])])->meta['card_type_name'])->toBeNull();
});

it('verifies from a signed webhook payload in context', function () {
    $result = cybersource()->verify('ORDER-1', Money::rupees(100), ['webhook' => jsonFixture('card/cybersource/callback_accept.json')]);
    expect($result->status)->toBe(PaymentStatus::Completed)->and($result->meta['source'])->toBe('webhook');
});

// ------------------------------------------------------------------ REST: JWT auth

it('authenticates REST calls with a shared-secret JWT when rest_auth=jwt', function () {
    Http::fake(['apitest.cybersource.com/tss/v2/searches' => Http::response(jsonFixture('card/cybersource/tss_search_found.json'))]);

    cybersourceRest(['rest_auth' => 'jwt'])->verify('ORDER-1');

    Http::assertSent(function ($request) {
        $auth = $request->header('Authorization')[0] ?? '';
        if (! str_starts_with($auth, 'Bearer ')) {
            return false;
        }
        [$h, $c, $s] = explode('.', substr($auth, 7));
        $b64d = fn (string $v) => base64_decode(strtr($v, '-_', '+/').str_repeat('=', (4 - strlen($v) % 4) % 4), true);
        $header = json_decode($b64d($h), true);
        $claims = json_decode($b64d($c), true);
        $expectedSig = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$c", 'shared-secret', true)), '+/', '-_'), '=');

        return $request->hasHeader('Signature') === false
            && $header === ['alg' => 'HS256', 'typ' => 'JWT', 'kid' => 'kid-1234']
            && $claims['digest'] === base64_encode(hash('sha256', $request->body(), true))
            && $claims['digestAlgorithm'] === 'SHA-256'
            && $claims['iat'] === Carbon::now()->getTimestamp()
            && $claims['exp'] === $claims['iat'] + 120
            && $claims['iss'] === 'mid'
            && preg_match('/^[0-9a-f-]{36}$/', $claims['jti']) === 1
            && $claims['request-host'] === 'apitest.cybersource.com'
            && $claims['request-method'] === 'post'
            && $claims['request-resource-path'] === '/tss/v2/searches'
            && $claims['v-c-jwt-version'] === '2'
            && $claims['v-c-merchant-id'] === 'mid'
            && $s === $expectedSig
            && $request->header('v-c-merchant-id')[0] === 'mid';
    });
});

// ------------------------------------------------------------------ REST: refunds

it('refunds a sale through POST /pts/v2/payments/{id}/refunds', function () {
    Http::fake(['apitest.cybersource.com/pts/v2/payments/7390000000000000000001/refunds' => Http::response(jsonFixture('card/cybersource/refund_pending.json'), 201)]);

    $result = cybersourceRest()->refund(new RefundRequest('ORDER-1', '7390000000000000000001', Money::rupees(100)));

    Http::assertSent(fn ($r) => $r->url() === 'https://apitest.cybersource.com/pts/v2/payments/7390000000000000000001/refunds'
        && $r->method() === 'POST'
        && json_decode($r->body(), true) === ['clientReferenceInformation' => ['code' => 'ORDER-1'], 'orderInformation' => ['amountDetails' => ['totalAmount' => '100.00', 'currency' => 'NPR']]]
        && str_contains($r->header('Signature')[0], 'request-target')
        && $r->header('Digest')[0] === 'SHA-256='.base64_encode(hash('sha256', $r->body(), true)));

    expect($result->success)->toBeTrue()
        ->and($result->provider)->toBe(Provider::Cybersource)
        ->and($result->reference)->toBe('ORDER-1')
        ->and($result->refundReference)->toBe('7390000000000000000009')
        ->and($result->amount->paisa)->toBe(10000)
        ->and($result->raw['status'])->toBe('PENDING');
});

it('looks up the payment id and amount for a full refund by reference', function () {
    Http::fake([
        'apitest.cybersource.com/tss/v2/searches' => Http::response(jsonFixture('card/cybersource/tss_search_found.json')),
        'apitest.cybersource.com/pts/v2/payments/*' => Http::response(jsonFixture('card/cybersource/refund_pending.json'), 201),
    ]);

    $result = cybersourceRest()->refund(new RefundRequest('ORDER-1'));

    expect($result->success)->toBeTrue()->and($result->amount->paisa)->toBe(10000);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/pts/v2/payments/7390000000000000000001/refunds')
        && json_decode($r->body(), true)['orderInformation']['amountDetails']['totalAmount'] === '100.00');
});

it('returns an unsuccessful RefundResult when Cybersource declines the refund', function () {
    Http::fake(['apitest.cybersource.com/pts/v2/payments/*' => Http::response(jsonFixture('card/cybersource/refund_declined.json'), 201)]);

    $result = cybersourceRest()->refund(new RefundRequest('ORDER-1', '7390000000000000000001', Money::rupees(50)));

    expect($result->success)->toBeFalse()
        ->and($result->refundReference)->toBe('7390000000000000000010')
        ->and($result->message)->toContain('General decline');
});

it('throws GatewayException when the refund call fails at HTTP level', function () {
    Http::fake(['apitest.cybersource.com/pts/v2/payments/*' => Http::response(['status' => 'INVALID_REQUEST', 'reason' => 'INVALID_DATA', 'message' => 'Declined - One or more fields in the request contains invalid data'], 400)]);
    cybersourceRest()->refund(new RefundRequest('ORDER-1', '7390000000000000000001', Money::rupees(50)));
})->throws(GatewayException::class, 'invalid data');

it('refuses to refund without REST credentials or a completed payment', function () {
    expect(fn () => cybersource()->refund(new RefundRequest('ORDER-1', 'x', Money::rupees(1))))
        ->toThrow(GatewayException::class, 'require merchant_id');

    Http::fake(['apitest.cybersource.com/tss/v2/searches' => Http::response(jsonFixture('card/cybersource/tss_search_empty.json'))]);
    expect(fn () => cybersourceRest()->refund(new RefundRequest('ORDER-404')))
        ->toThrow(GatewayException::class, 'no completed payment');
});

// ------------------------------------------------------------------ REST: void and authorization reversal
// Format: https://github.com/CyberSource/cybersource-rest-client-php (docs/Model/VoidPaymentRequest.md,
// PtsV2PaymentsVoidsPost201Response.md, AuthReversalRequest.md, PtsV2PaymentsReversalsPost201Response.md)

it('voids a payment by its transaction id', function (string $status, bool $success) {
    Http::fake(['*/voids' => Http::response(['id' => 'V1', 'status' => $status], 201)]);

    $result = cybersourceRest()->void(new RefundRequest('ORDER-1', '7390000000000000000001'));

    expect($result->success)->toBe($success)->and($result->refundReference)->toBe('V1');
    Http::assertSent(fn ($r) => $r->url() === 'https://apitest.cybersource.com/pts/v2/payments/7390000000000000000001/voids'
        && $r->data() === ['clientReferenceInformation' => ['code' => 'ORDER-1']]);
})->with([['VOIDED', true], ['CANCELLED', true], ['FAILED', false]]);

it('does not guess the outcome of a void', function () {
    Http::fake(['*/voids' => Http::response(['id' => 'V1'], 201)]);
    cybersourceRest()->void(new RefundRequest('ORDER-1', 'T1'));
})->throws(GatewayException::class, 'unexpected status');

it('looks up the transaction id for a void when it is not known', function () {
    Http::fake([
        '*/searches' => Http::response(jsonFixture('card/cybersource/tss_search_found.json')),
        '*/voids' => Http::response(['id' => 'V1', 'status' => 'VOIDED'], 201),
    ]);

    expect(cybersourceRest()->void(new RefundRequest('ORDER-1'))->success)->toBeTrue();
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/pts/v2/payments/7390000000000000000001/voids'));
});

it('reverses an authorization with the amount processors require', function () {
    Http::fake([
        '*/searches' => Http::response(jsonFixture('card/cybersource/tss_search_found.json')),
        '*/reversals' => Http::response(['id' => 'R1', 'status' => 'REVERSED'], 201),
    ]);

    $result = cybersourceRest()->reverseAuthorization('ORDER-1');

    expect($result->status)->toBe(PaymentStatus::Cancelled)->and($result->providerReference)->toBe('R1');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/7390000000000000000001/reversals')
        && $r['reversalInformation'] === ['amountDetails' => ['totalAmount' => '100.00', 'currency' => 'NPR']]);
});

it('does not report a reversal it cannot confirm', function () {
    Http::fake(['*/reversals' => Http::response(['id' => 'R1', 'status' => 'SOMETHING'], 201)]);

    expect(cybersourceRest()->reverseAuthorization('ORDER-1', 'T1', Money::rupees(100))->status)->toBe(PaymentStatus::Ambiguous);
});

it('does not guess the outcome of a refund', function () {
    Http::fake(['*/refunds' => Http::response(['id' => 'R1'], 201)]);
    cybersourceRest()->refund(new RefundRequest('ORDER-1', 'T1', Money::rupees(100)));
})->throws(GatewayException::class, 'unexpected status');
