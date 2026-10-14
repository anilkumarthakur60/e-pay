<?php

namespace Anil\EPay\DTO;

use Anil\EPay\Support\ReferenceGenerator;
use InvalidArgumentException;

final class PaymentRequest
{
    /** @var LineItem[] */
    public readonly array $items;

    public readonly string $reference;

    public function __construct(
        public readonly Money $amount,
        ?string $reference = null,
        public readonly string $description = 'Payment',
        public readonly ?Customer $customer = null,
        public readonly ?string $successUrl = null,
        public readonly ?string $failureUrl = null,
        public readonly ?Money $taxAmount = null,
        public readonly ?Money $serviceCharge = null,
        public readonly ?Money $deliveryCharge = null,
        array $items = [],
        public readonly array $meta = [],
    ) {
        $this->reference = $reference ?? ReferenceGenerator::make();

        if ($this->reference === '' || strlen($this->reference) > 64) {
            throw new InvalidArgumentException('Reference must be 1-64 characters.');
        }
        if (! preg_match('/^[A-Za-z0-9_\-]+$/', $this->reference)) {
            throw new InvalidArgumentException('Reference may only contain letters, digits, dash and underscore.');
        }
        if ($amount->isZero()) {
            throw new InvalidArgumentException('Amount must be greater than zero.');
        }

        foreach ($items as $item) {
            if (! $item instanceof LineItem) {
                throw new InvalidArgumentException('Items must be LineItem instances.');
            }
        }
        $this->items = array_values($items);
    }

    public static function make(Money $amount, ?string $reference = null): self
    {
        return new self($amount, $reference);
    }

    /**
     * Base amount plus all surcharges. Providers that need a breakdown (eSewa) use the parts.
     */
    public function totalAmount(): Money
    {
        $total = $this->amount;
        foreach ([$this->taxAmount, $this->serviceCharge, $this->deliveryCharge] as $part) {
            if ($part) {
                $total = $total->add($part);
            }
        }

        return $total;
    }

    public function with(array $overrides): self
    {
        return new self(
            amount: $overrides['amount'] ?? $this->amount,
            reference: $overrides['reference'] ?? $this->reference,
            description: $overrides['description'] ?? $this->description,
            customer: $overrides['customer'] ?? $this->customer,
            successUrl: $overrides['successUrl'] ?? $this->successUrl,
            failureUrl: $overrides['failureUrl'] ?? $this->failureUrl,
            taxAmount: $overrides['taxAmount'] ?? $this->taxAmount,
            serviceCharge: $overrides['serviceCharge'] ?? $this->serviceCharge,
            deliveryCharge: $overrides['deliveryCharge'] ?? $this->deliveryCharge,
            items: $overrides['items'] ?? $this->items,
            meta: $overrides['meta'] ?? $this->meta,
        );
    }

    public function toArray(): array
    {
        return [
            'amount' => $this->amount->paisa,
            'total_amount' => $this->totalAmount()->paisa,
            'currency' => $this->amount->currency,
            'reference' => $this->reference,
            'description' => $this->description,
            'customer' => $this->customer?->toArray(),
            'success_url' => $this->successUrl,
            'failure_url' => $this->failureUrl,
            'tax_amount' => $this->taxAmount?->paisa,
            'service_charge' => $this->serviceCharge?->paisa,
            'delivery_charge' => $this->deliveryCharge?->paisa,
            'items' => array_map(fn (LineItem $i) => $i->toArray(), $this->items),
            'meta' => $this->meta,
        ];
    }
}
