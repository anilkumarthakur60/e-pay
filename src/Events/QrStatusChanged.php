<?php

namespace Anil\EPay\Events;

use Anil\EPay\Enums\PaymentStatus;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class QrStatusChanged implements ShouldBroadcast
{
    public function __construct(
        public readonly string $reference,
        public readonly PaymentStatus $status,
    ) {}

    public function broadcastOn(): array
    {
        return [new Channel('epay.qr.'.hash('sha256', $this->reference))];
    }

    public function broadcastAs(): string
    {
        return 'QrStatusChanged';
    }

    public function broadcastWith(): array
    {
        return ['status' => $this->status->value];
    }
}
