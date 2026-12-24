<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayServiceProvider;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\UnsupportedOperationException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Transaction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\AssertionFailedError;

function driverOutput(string $command, array $arguments = []): string
{
    Artisan::call($command, $arguments);

    return Artisan::output();
}

/** The epay:drivers table row for one instance. */
function driverRow(string $name): string
{
    return collect(explode("\n", driverOutput('epay:drivers')))->first(fn ($line) => str_contains($line, "| {$name} "), '');
}

const BANK_CARD = ['access_key' => 'a', 'profile_id' => 'p', 'secret_key' => 's'];

// ---------------------------------------------------------------- metadata per instance

it('lets each instance set its own label, channel, logo and verification', function () {
    $this->configureDriver('khalti', ['secret_key' => 'k', 'label' => 'Khalti (tickets)', 'channel' => 'custom', 'logo' => '/k.svg', 'verified' => false]);

    expect(EPay::driver('khalti')->metadata())->toBe(['key' => 'khalti', 'label' => 'Khalti (tickets)', 'channel' => 'custom', 'verified' => false, 'logo' => '/k.svg']);
});

it('names the bank on card instances', function () {
    $this->configureDriver('nicasia', BANK_CARD);
    $this->configureDriver('sbl', BANK_CARD);

    expect(EPay::driver('nicasia')->metadata()['label'])->toBe('Card (NIC Asia Bank)')
        ->and(EPay::driver('sbl')->metadata()['label'])->toBe('Card (Siddhartha Bank)');
});

it('decides live use from the instance, whatever it is called', function () {
    $this->configureDriver('my-bank', ['driver' => 'cybersource', 'mode' => 'live'] + BANK_CARD);
    expect(fn () => EPay::driver('my-bank'))->toThrow(ConfigurationException::class);

    $this->configureDriver('my-bank', ['verified' => true]);
    expect(EPay::driver('my-bank')->metadata()['verified'])->toBeTrue();
});

// ---------------------------------------------------------------- capabilities

it('lists only capabilities that work with the current configuration', function () {
    $this->configureDriver('nicasia', BANK_CARD);
    expect(driverRow('nicasia'))->toContain('webhook')->not->toContain('refund');

    $this->configureDriver('nicasia', ['merchant_id' => 'M', 'rest_key_id' => 'k', 'rest_shared_secret' => 'x']);
    expect(driverRow('nicasia'))->toContain('refund');
});

it('refuses an unsupported operation before anything is stored', function () {
    $this->configureDriver('nicasia', BANK_CARD);
    Transaction::create(['reference' => 'CAP-1', 'driver' => 'nicasia', 'provider' => 'cybersource', 'mode' => 'sandbox', 'status' => 'completed', 'amount' => 10000, 'currency' => 'NPR']);
    expect(fn () => EPay::refund('CAP-1'))->toThrow(UnsupportedOperationException::class);
    expect(Transaction::sole()->refunds()->count())->toBe(0);

    $this->configureDriver('fonepay', ['merchant_code' => 'M', 'secret_key' => 'k']);
    expect(EPay::driver('fonepay')->supports(Capability::Qr))->toBeFalse();
    expect(fn () => EPay::qr(PaymentRequest::make(Money::rupees(100), 'CAP-2'), 'fonepay'))->toThrow(UnsupportedOperationException::class);
    expect(Transaction::count())->toBe(1);
});

// ---------------------------------------------------------------- available()

it('lists each usable method once with its label, channel and logo', function () {
    $this->configureDriver('khalti', ['secret_key' => 'k', 'logo' => '/khalti.svg']);
    $this->configureDriver('nicasia', BANK_CARD);
    $this->configureDriver('gibl', BANK_CARD);

    $methods = collect(EPay::available(Money::rupees(100)))->keyBy('key');

    expect($methods->only(['esewa', 'khalti', 'nicasia', 'gibl']))->toHaveCount(4)
        ->and($methods['khalti'])->toMatchArray(['label' => 'Khalti', 'channel' => 'wallet', 'logo' => '/khalti.svg'])
        ->and($methods->has('connectips'))->toBeFalse()
        ->and(collect(EPay::available(Money::rupees(5)))->pluck('key'))->toContain('esewa')->not->toContain('khalti');
});

// ---------------------------------------------------------------- test helpers

function fakeCheckout(string $reference): void
{
    EPay::fake();
    EPay::checkout(PaymentRequest::make(Money::rupees(100), $reference), 'khalti');
}

it('settles a payment after the customer has left', function () {
    Event::fake([PaymentSucceeded::class]);
    fakeCheckout('HELP-1');

    EPay::settleLate('HELP-1');

    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    expect(fn () => EPay::settleLate('NOPE'))->toThrow(AssertionFailedError::class);
});

it('delivers a webhook and checks that it was handled', function () {
    Event::fake([PaymentSucceeded::class]);
    fakeCheckout('HELP-2');
    expect(fn () => EPay::assertWebhookHandled('HELP-2'))->toThrow(AssertionFailedError::class);

    EPay::sendWebhook('HELP-2')->assertOk();
    EPay::sendWebhook('HELP-2')->assertOk();

    EPay::assertWebhookHandled('HELP-2');
    EPay::assertWebhookHandled('HELP-2', 'fake');
    expect(fn () => EPay::assertWebhookHandled('HELP-2', 'esewa'))->toThrow(AssertionFailedError::class);
    expect(Transaction::sole()->status)->toBe(PaymentStatus::Completed);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('refunds, and can make the next refund fail', function () {
    fakeCheckout('HELP-3');
    EPay::settleLate('HELP-3');
    EPay::assertNotRefunded('HELP-3');

    EPay::failNextRefund('Balance too low');
    expect(EPay::refund('HELP-3')->success)->toBeFalse();
    EPay::assertNotRefunded('HELP-3');
    expect(Transaction::sole()->refunds()->sole()->failure_reason)->toBe('Balance too low');

    EPay::refund('HELP-3', Money::rupees(40));
    EPay::assertRefunded('HELP-3', Money::rupees(40));
    expect(fn () => EPay::assertNotRefunded('HELP-3'))->toThrow(AssertionFailedError::class);
});

// ---------------------------------------------------------------- translations

it('has the same messages in English and Nepali', function () {
    $en = require __DIR__.'/../../resources/lang/en/messages.php';
    $ne = require __DIR__.'/../../resources/lang/ne/messages.php';

    expect(array_keys(Arr::dot($ne)))->toBe(array_keys(Arr::dot($en)));
    foreach (PaymentStatus::cases() as $status) {
        expect($en['status'])->toHaveKey($status->value);
    }
});

it('shows the pages in the current language', function () {
    $ne = require __DIR__.'/../../resources/lang/ne/messages.php';
    fakeCheckout('LANG-1');
    app()->setLocale('ne');

    $this->get('/epay/fake/LANG-1')->assertOk()->assertSee('lang="ne"', false)->assertSee($ne['approve']);
    $this->get('/epay/qr/LANG-1')->assertOk()->assertSee('lang="ne"', false)->assertSee($ne['amount'])->assertDontSee('Amount');
    $html = EPay::driver('fake')->initiate(PaymentRequest::make(Money::rupees(1), 'LANG-2'))->toHtml();
    expect($html)->toContain('lang="ne"')->toContain($ne['redirecting'])->not->toContain('Redirecting')
        ->and(PaymentStatus::Completed->label())->toBe($ne['status']['completed']);
});

it('lets the application publish the translations', function () {
    expect(ServiceProvider::pathsToPublish(EPayServiceProvider::class, 'epay-lang'))->not->toBeEmpty();
});

// ---------------------------------------------------------------- epay:check --ping

it('reports what the provider answered to a ping', function (Closure $answer, bool $ok, string $output) {
    $this->configureDriver('khalti', ['secret_key' => 'k', 'mode' => 'sandbox']);
    Http::fake(['*' => $answer]);

    expect(Artisan::call('epay:check', ['driver' => ['khalti'], '--ping' => true]))->toBe($ok ? 0 : 1)
        ->and(Artisan::output())->toContain($output)
        ->and(Transaction::count())->toBe(0);
})->with([
    'unknown payment' => [fn () => fn () => Http::response(['detail' => 'Not found.'], 404), true, 'HTTP 404'],
    'bad key' => [fn () => fn () => Http::response(['detail' => 'Invalid token.'], 401), false, 'rejected the credentials'],
    'provider down' => [fn () => fn () => Http::response('<html>', 503), false, 'HTTP 503'],
    'unreachable' => [fn () => fn () => throw new ConnectionException('timed out'), false, 'could not be reached'],
    'other error' => [fn () => fn () => Http::response(['detail' => 'Merchant is disabled'], 400), false, 'Merchant is disabled'],
]);

it('says when a driver has nothing to ping', function () {
    $this->configureDriver('nicasia', BANK_CARD);
    Http::fake();

    expect(driverOutput('epay:check', ['driver' => ['nicasia'], '--ping' => true]))->toContain('cannot be checked');
    Http::assertNothingSent();
});

it('sends a well-formed reference when pinging', function () {
    Http::fake(['*' => Http::response(['status' => 'NOT_FOUND'])]);

    $this->artisan('epay:check', ['driver' => ['esewa'], '--ping' => true])->assertSuccessful();

    Http::assertSent(fn ($r) => preg_match('/^PING[A-Z0-9]+$/', $r['transaction_uuid']) === 1);
});

it('ignores the removed npi driver left in a published config', function () {
    test()->configureDriver('npi', ['driver' => 'npi', 'merchant_id' => 'M', 'app_id' => 'A', 'app_name' => 'N', 'app_password' => 'P', 'pfx_path' => 'x', 'pfx_password' => 'x']);

    expect(array_column(EPay::available(), 'key'))->not->toContain('npi');
    $this->artisan('epay:drivers')->assertSuccessful();
    expect(fn () => EPay::driver('npi'))->toThrow(ConfigurationException::class);
    $this->post('/epay/webhook/npi')->assertNotFound();
});

it('offers the configured methods under EPay::fake, so a chosen method can be validated', function () {
    EPay::fake();

    expect(array_column(EPay::available(), 'key'))->toContain('khalti', 'esewa')
        ->and(EPay::available(merchant: 'shop-a'))->toHaveCount(count(EPay::available()));
});
