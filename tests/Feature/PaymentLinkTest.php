<?php

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Events\DuplicatePayment;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\PaymentLink;
use Anil\EPay\Models\Transaction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

function payLink(PaymentLink $link, string $method = 'khalti')
{
    return test()->post($link->url(), ['payment_method' => $method]);
}

it('takes a payment through a shared link once', function () {
    EPay::fake();
    $link = EPay::paymentLink(Money::rupees(1500), 'Invoice <7>');

    $this->get($link->url())->assertOk()->assertSee('1500.00')->assertSee('Invoice <7>')->assertSee('noindex', false);
    $page = payLink($link)->assertRedirect()->headers->get('Location');
    $payment = Transaction::sole();
    expect($payment->only('amount', 'payment_link_id', 'description'))->toBe(['amount' => 150000, 'payment_link_id' => $link->id, 'description' => 'Invoice <7>'])
        ->and($link->wasPaid())->toBeFalse();
    $this->get($page)->assertOk();

    FakeDriver::settle($payment->reference, PaymentStatus::Completed);
    EPay::confirm($payment->reference);

    expect($link->wasPaid())->toBeTrue()->and($link->payments()->count())->toBe(1);
    $this->get($link->url())->assertOk()->assertSee('already been paid')->assertDontSee('<form', false);
    payLink($link)->assertRedirect($link->url());
    expect(Transaction::count())->toBe(1);
});

it('allows another try after a failure', function () {
    EPay::fake();
    $link = EPay::paymentLink(Money::rupees(100));

    payLink($link);
    FakeDriver::settle(Transaction::sole()->reference, PaymentStatus::Failed);
    EPay::confirm(Transaction::sole()->reference);
    payLink($link)->assertRedirect();

    expect($link->payments()->count())->toBe(2);
});

it('checks an earlier attempt before starting another', function () {
    EPay::fake();
    $link = EPay::paymentLink(Money::rupees(100));
    payLink($link);
    FakeDriver::settle(Transaction::sole()->reference, PaymentStatus::Completed); // paid, but never returned

    payLink($link)->assertRedirect($link->url());

    expect(Transaction::count())->toBe(1)->and($link->wasPaid())->toBeTrue();
});

it('reports when two attempts through one link are both paid', function () {
    Event::fake([DuplicatePayment::class]);
    EPay::fake();
    $link = EPay::paymentLink(Money::rupees(100));
    payLink($link);
    payLink($link);

    foreach (Transaction::all() as $payment) {
        FakeDriver::settle($payment->reference, PaymentStatus::Completed);
        EPay::confirm($payment->reference);
    }

    Event::assertDispatchedTimes(DuplicatePayment::class, 1);
});

it('does not take money after a link expires or is cancelled', function () {
    EPay::fake();
    $expired = EPay::paymentLink(Money::rupees(100), expiresAt: now()->addDay());
    $cancelled = EPay::paymentLink(Money::rupees(100));
    $cancelled->cancel();
    $this->travel(2)->days();

    foreach ([$expired, $cancelled] as $link) {
        $this->get($link->url())->assertOk()->assertSee('no longer available')->assertDontSee('<form', false);
        payLink($link)->assertRedirect($link->url());
    }
    expect(Transaction::count())->toBe(0);
    $this->get('/epay/pay/unknown')->assertNotFound();
});

it('ignores an amount sent by the customer and refuses unknown methods', function () {
    EPay::fake();
    $link = EPay::paymentLink(Money::rupees(100));

    payLink($link, 'nobody')->assertSessionHasErrors('payment_method');
    $this->post($link->url(), ['payment_method' => 'khalti', 'amount' => 1]);

    expect(Transaction::sole()->amount)->toBe(10000);
});

it('attaches the payment to your order and merchant', function () {
    EPay::fake();
    Schema::create('users', fn (Blueprint $table) => $table->id());
    User::query()->insert(['id' => 5]);
    $order = User::find(5);

    $link = EPay::paymentLink(Money::rupees(100), payable: $order, merchant: 'shop-a');
    payLink($link)->assertRedirect();

    $payment = $link->payments()->sole();
    expect($payment->merchant)->toBe('shop-a')->and($payment->payable->is($order))->toBeTrue();
});

it('shows an error on the page when the provider is down', function () {
    $this->configureDriver('khalti', ['secret_key' => 'k']);
    Http::fake(fn () => throw new ConnectionException('timed out'));
    $link = EPay::paymentLink(Money::rupees(100));

    $this->from($link->url())->followingRedirects()->post($link->url(), ['payment_method' => 'khalti'])->assertOk()->assertSee('could not be started');
});

it('refuses a link that could never be paid', function (Closure $make) {
    $make();
})->with([
    'nothing to pay' => [fn () => EPay::paymentLink(Money::zero())],
    'already expired' => [fn () => EPay::paymentLink(Money::rupees(100), expiresAt: now()->subMinute())],
])->throws(InvalidArgumentException::class);
