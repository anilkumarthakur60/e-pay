<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Models\Webhook;
use Anil\EPay\Tests\Support\SignedHookDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** A platform with its own Khalti account and two shops with theirs. */
function platform(array $shops = []): void
{
    test()->configureDriver('khalti', ['secret_key' => 'platform-key', 'mode' => 'sandbox']);
    Http::fake([
        '*initiate/' => fn ($r) => Http::response(['pidx' => 'P-'.$r['purchase_order_id'], 'payment_url' => 'https://pay.test']),
        '*lookup/' => fn ($r) => Http::response(['pidx' => $r['pidx'], 'total_amount' => 10000, 'status' => 'Completed', 'transaction_id' => 'T']),
        '*refund/' => Http::response(['detail' => 'Transaction refund successful.']),
    ]);
    $shops += ['shop-a' => ['secret_key' => 'key-a'], 'shop-b' => ['secret_key' => 'key-b']];
    EPay::resolveMerchantUsing(fn (string $merchant, string $driver) => $shops[$merchant] ?? null);
}

function shopCheckout(string $reference, ?string $merchant = 'shop-a'): void
{
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'khalti', merchant: $merchant);
}

/** @return list<string> the keys used in calls to the provider, in order */
function keysSent(): array
{
    return Http::recorded()->map(fn ($pair) => str_replace('Key ', '', $pair[0]->header('Authorization')[0]))->all();
}

it('starts a payment with the merchant\'s credentials and callback address', function () {
    platform();

    shopCheckout('SHOP-1');

    expect(Transaction::sole()->merchant)->toBe('shop-a')->and(keysSent())->toBe(['key-a']);
    Http::assertSent(fn (Request $r) => str_ends_with($r['return_url'], '/epay/callback/khalti/shop-a'));
});

it('uses the merchant\'s credentials for the callback, recheck, status and refund', function () {
    platform();
    foreach (['SHOP-2', 'SHOP-3', 'SHOP-4'] as $reference) {
        shopCheckout($reference);
    }

    $this->get('/epay/callback/khalti/shop-a?pidx=P-SHOP-2&purchase_order_id=SHOP-2&status=Completed')->assertRedirectContains('/paid');
    dispatch_sync(new RecheckPendingPayment('SHOP-3'));
    EPay::confirm('SHOP-4');
    EPay::refund('SHOP-2');

    expect(array_unique(keysSent()))->toBe(['key-a'])->and(keysSent())->toHaveCount(8)
        ->and(Transaction::where('status', 'completed')->count())->toBe(2)
        ->and(Transaction::reference('SHOP-2')->first()->status)->toBe(PaymentStatus::Refunded);
});

it('refuses a callback that arrives through another merchant', function (string $path) {
    platform();
    shopCheckout('SHOP-5');

    $this->get("/epay/callback/khalti{$path}?pidx=P-SHOP-5&purchase_order_id=SHOP-5&status=Completed")->assertRedirectContains('status=error');

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Initiated)->and(keysSent())->toBe(['key-a']);
})->with(['another shop' => '/shop-b', 'the platform' => '']);

it('refuses a platform payment that arrives through a merchant', function () {
    platform();
    shopCheckout('SHOP-6', null);

    $this->get('/epay/callback/khalti/shop-a?pidx=P-SHOP-6&purchase_order_id=SHOP-6&status=Completed')->assertRedirectContains('status=error');

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Initiated)->and(keysSent())->toBe(['platform-key']);
});

it('never fills a merchant\'s missing credentials from the platform', function (string $driver, array $platform, array $merchant) {
    test()->configureDriver($driver, $platform);
    EPay::resolveMerchantUsing(fn () => $merchant);

    expect(fn () => EPay::driver($driver, 'shop-a'))->toThrow(ConfigurationException::class);
})->with([
    'Khalti' => ['khalti', ['secret_key' => 'platform-key'], []],
    'eSewa and its test defaults' => ['esewa', [], ['product_code' => 'SHOP']],
]);

it('does not lend a merchant the platform\'s optional credentials', function () {
    test()->configureDriver('nicasia', ['access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 's', 'merchant_id' => 'PLATFORM', 'rest_key_id' => 'k', 'rest_shared_secret' => 'x']);
    EPay::resolveMerchantUsing(fn () => ['access_key' => 'a2', 'profile_id' => 'p2', 'secret_key' => 's2']);

    expect(EPay::driver('nicasia')->hasRestCredentials())->toBeTrue()
        ->and(EPay::driver('nicasia', 'shop-a')->hasRestCredentials())->toBeFalse()
        ->and(EPay::driver('nicasia', 'shop-a')->metadata()['label'])->toContain('NIC Asia');
});

it('does not let merchant settings switch the driver or unlock live mode', function (array $settings) {
    platform(['shop-c' => $settings + ['merchant_id' => 'M', 'secret_key' => 'k', 'mode' => 'live']]);

    expect(fn () => EPay::driver('moco', 'shop-c'))->toThrow(ConfigurationException::class);
})->with([[['allow_live' => true]], [['verified' => true]], [['driver' => 'khalti']]]);

it('does not share driver instances between merchants', function () {
    platform();

    $a = EPay::driver('khalti', 'shop-a');

    expect(EPay::driver('khalti', 'shop-b'))->not->toBe($a)->and(EPay::driver('khalti'))->not->toBe($a)
        ->and(EPay::driver('khalti'))->toBe(EPay::driver('khalti'));
});

it('refuses unknown merchants, a missing resolver and unsafe names', function () {
    platform();
    expect(fn () => shopCheckout('SHOP-7', 'nobody'))->toThrow(ConfigurationException::class, 'nobody');
    expect(fn () => shopCheckout('SHOP-7', 'a/../b'))->toThrow(InvalidArgumentException::class);
    $this->get('/epay/callback/khalti/nobody?pidx=P')->assertNotFound();

    app()->forgetInstance(EPayManager::class);
    EPay::clearResolvedInstances();
    expect(fn () => shopCheckout('SHOP-7'))->toThrow(ConfigurationException::class, 'resolveMerchantUsing');
    expect(Transaction::count())->toBe(0);
});

it('lists the methods a merchant can offer', function () {
    platform();

    expect(array_column(EPay::available(merchant: 'shop-a'), 'key'))->toContain('khalti')
        ->and(array_column(EPay::available(merchant: 'nobody'), 'key'))->not->toContain('khalti');
});

it('accepts a merchant\'s webhook, stores it and can replay it', function () {
    $this->configureHookBank('platform-secret');
    EPay::resolveMerchantUsing(fn () => ['hook_secret' => 'shop-secret']);
    $payment = ['driver' => 'hookbank', 'provider' => 'hookbank', 'mode' => 'sandbox', 'status' => 'pending', 'amount' => 10000, 'currency' => 'NPR'];
    Transaction::create($payment + ['reference' => 'SHOP-8', 'merchant' => 'shop-a']);
    $body = json_encode(['referenceId' => 'SHOP-8', 'status' => 'SUCCESS', 'txnAmount' => 10000, 'transactionId' => 'T-1']);
    $server = ['HTTP_X_HOOK_SIGNATURE' => SignedHookDriver::sign($body, 'shop-secret'), 'CONTENT_TYPE' => 'application/json'];
    $post = fn (string $merchant) => $this->call('POST', "/epay/webhook/hookbank/{$merchant}", [], [], [], $server, $body);

    $post('shop-b')->assertStatus(422);
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Pending);
    $post('shop-a')->assertOk();
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);

    Transaction::sole()->update(['status' => 'pending']);
    $this->artisan('epay:webhook-replay', ['id' => [Webhook::where('status', 'completed')->sole()->id]])->assertSuccessful();
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
});

it('works with EPay::fake without real merchant credentials', function () {
    EPay::fake();
    $redirect = EPay::checkout(PaymentRequest::make(Money::rupees(100), 'SHOP-9'), 'khalti', merchant: 'shop-a');

    $this->get($redirect->url)->assertOk();
    $next = $this->post('/epay/fake/SHOP-9', ['outcome' => 'completed'])->headers->get('Location');
    $this->get($next)->assertRedirectContains('/paid');

    expect(Transaction::sole()->merchant)->toBe('shop-a')->and(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
});
