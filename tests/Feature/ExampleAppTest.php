<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Models\Transaction;
use App\Listeners\MarkOrderPaid;
use App\Models\Order;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

const EXAMPLE = __DIR__.'/../../examples/order-payment';

/** Install the example the way its README says, with a paying customer and one unpaid order. */
function exampleOrder(): Order
{
    foreach (['Models/Order', 'Listeners/MarkOrderPaid', 'Http/Controllers/OrderPaymentController'] as $class) {
        require_once EXAMPLE."/app/{$class}.php";
    }
    (require EXAMPLE.'/database/migrations/2026_01_01_000000_create_orders_table.php')->up();
    Route::middleware('web')->group(EXAMPLE.'/routes/web.php');
    Route::get('/login', fn () => 'login')->name('login');
    Route::getRoutes()->refreshNameLookups();
    app('view')->addLocation(EXAMPLE.'/resources/views');
    Event::listen(PaymentSucceeded::class, MarkOrderPaid::class);
    Gate::define('refund-orders', fn (User $user) => $user->getKey() === 99);
    EPay::fake();
    test()->actingAs(exampleUser(1));

    return Order::create(['user_id' => 1, 'number' => 'INV-7', 'total_paisa' => 150000]);
}

function exampleUser(int $id): User
{
    return (new User)->forceFill(['id' => $id, 'name' => 'Sita', 'email' => 'sita@example.com']);
}

function payExample(Order $order, string $outcome): void
{
    $page = test()->post("/orders/{$order->id}/pay", ['driver' => 'khalti'])->assertRedirect()->headers->get('Location');
    $next = test()->post($page, ['outcome' => $outcome])->assertRedirect()->headers->get('Location');
    test()->get($next)->assertRedirect();
}

it('runs the example: a declined payment, a second try and a partial refund', function () {
    $order = exampleOrder();
    $this->get("/orders/{$order->id}")->assertOk()->assertSee('1500.00')->assertSee('Pay');

    payExample($order, 'failed');
    expect($order->fresh()->paid_at)->toBeNull();

    payExample($order, 'completed');
    expect($order->fresh()->paid_at)->not->toBeNull()
        ->and($order->payments()->pluck('status')->map->value->sort()->values()->all())->toBe(['completed', 'failed'])
        ->and($order->payments()->distinct()->count('reference'))->toBe(2);
    $this->post("/orders/{$order->id}/pay", ['driver' => 'khalti'])->assertStatus(409);

    $this->post("/orders/{$order->id}/refund", ['rupees' => '500'])->assertForbidden();
    $this->actingAs(exampleUser(99))->post("/orders/{$order->id}/refund", ['rupees' => '500'])->assertRedirect();
    $paid = Transaction::where('status', PaymentStatus::PartiallyRefunded)->sole();
    EPay::assertRefunded($paid->reference, Money::rupees(500));
});

it('keeps the example\'s orders private and its input checked', function () {
    $order = exampleOrder();

    $this->post("/orders/{$order->id}/pay", ['driver' => 'not-a-driver'])->assertSessionHasErrors('driver');
    $this->actingAs(exampleUser(2))->get("/orders/{$order->id}")->assertForbidden();
    $this->post("/orders/{$order->id}/pay", ['driver' => 'khalti'])->assertForbidden();

    expect(Transaction::count())->toBe(0);
});
