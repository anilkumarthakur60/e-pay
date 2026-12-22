<?php

namespace Anil\EPay\DTO;

use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Carbon\CarbonInterface;

final class PaymentResult
{
    public function __construct(
        public readonly PaymentStatus $status,
        public readonly Provider|string $provider,
        public readonly string $reference,
        public readonly ?string $providerReference = null,
        public readonly ?Money $amount = null,
        public readonly ?Money $fee = null,
        public readonly ?CarbonInterface $paidAt = null,
        public readonly array $raw = [],
        public readonly bool $verified = false,
        public readonly ?string $message = null,
        public readonly array $meta = [],
    ) {}

    public function isSuccessful(): bool
    {
        return $this->status->isSuccessful();
    }

    public function isVerifiedSuccess(): bool
    {
        return $this->verified && $this->status->isSuccessful();
    }

    public function withVerified(bool $verified = true): self
    {
        return $this->with(['verified' => $verified]);
    }

    public function with(array $overrides): self
    {
        return new self(
            status: $overrides['status'] ?? $this->status,
            provider: $overrides['provider'] ?? $this->provider,
            reference: $overrides['reference'] ?? $this->reference,
            providerReference: $overrides['providerReference'] ?? $this->providerReference,
            amount: $overrides['amount'] ?? $this->amount,
            fee: $overrides['fee'] ?? $this->fee,
            paidAt: $overrides['paidAt'] ?? $this->paidAt,
            raw: $overrides['raw'] ?? $this->raw,
            verified: $overrides['verified'] ?? $this->verified,
            message: $overrides['message'] ?? $this->message,
            meta: $overrides['meta'] ?? $this->meta,
        );
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'provider' => $this->provider instanceof Provider ? $this->provider->value : $this->provider,
            'reference' => $this->reference,
            'provider_reference' => $this->providerReference,
            'amount' => $this->amount?->paisa,
            'fee' => $this->fee?->paisa,
            'paid_at' => $this->paidAt?->toIso8601String(),
            'verified' => $this->verified,
            'message' => $this->message,
            'meta' => $this->meta,
            'raw' => $this->raw,
        ];
    }
}
