<?php

namespace Anil\EPay\DTO;

final class LineItem
{
    public function __construct(
        public readonly string $identity,
        public readonly string $name,
        public readonly Money $unitPrice,
        public readonly int $quantity = 1,
    ) {}

    public function total(): Money
    {
        return Money::paisa($this->unitPrice->paisa * $this->quantity, $this->unitPrice->currency);
    }

    public function toArray(): array
    {
        return [
            'identity' => $this->identity,
            'name' => $this->name,
            'unit_price' => $this->unitPrice->paisa,
            'quantity' => $this->quantity,
            'total_price' => $this->total()->paisa,
        ];
    }
}
