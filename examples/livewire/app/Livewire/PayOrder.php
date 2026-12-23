<?php

namespace App\Livewire;

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Facades\EPay;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PayOrder extends Component
{
    #[Locked]
    public Order $order;

    public string $method = '';

    /** @var array{url: string, fields: array<string, mixed>}|null the form that opens a provider which needs a POST */
    #[Locked]
    public ?array $form = null;

    public function mount(): void
    {
        $this->method = $this->methods()[0]['key'] ?? '';
    }

    public function pay(): void
    {
        abort_unless((string) $this->order->user_id === (string) auth()->id(), 403);
        if ($this->order->refresh()->paid_at !== null) {
            $this->addError('method', 'This order is already paid.');

            return;
        }
        $this->validate(['method' => ['required', Rule::in(array_column($this->methods(), 'key'))]]);

        try {
            $redirect = EPay::checkout(new PaymentRequest(
                amount: Money::paisa($this->order->total_paisa),
                reference: EPay::newReference($this->method),
                description: "Order {$this->order->number}",
            ), $this->method, $this->order);
        } catch (EPayException|ConnectionException $e) {
            report($e);
            $this->addError('method', 'The payment could not be started. Try again or choose another method.');

            return;
        }

        if ($redirect->isPost()) {
            $this->form = ['url' => $redirect->url, 'fields' => $redirect->fields];
        } else {
            $this->redirect($redirect->fullUrl());
        }
    }

    public function render()
    {
        return view('livewire.pay-order', ['methods' => $this->methods()]);
    }

    private function methods(): array
    {
        return EPay::available(Money::paisa($this->order->total_paisa));
    }
}
