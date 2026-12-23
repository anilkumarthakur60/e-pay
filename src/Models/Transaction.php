<?php

namespace Anil\EPay\Models;

use Anil\EPay\Casts\Payload;
use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\InvalidTransitionException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $id
 * @property string $driver
 * @property Provider|string $provider
 * @property string $reference
 * @property ?string $provider_reference
 * @property int $amount
 * @property ?int $fee
 * @property string $currency
 * @property PaymentStatus $status
 * @property ?string $description
 * @property ?array $customer
 * @property ?array $meta
 * @property ?array $request_payload
 * @property ?array $callback_payload
 * @property ?array $verify_payload
 * @property ?string $failure_reason
 * @property int $attempts
 * @property ?string $merchant
 * @property ?CarbonInterface $next_recheck_at
 * @property ?CarbonInterface $verified_at
 * @property ?CarbonInterface $paid_at
 * @property ?string $mode
 * @property ?string $payable_type
 * @property int|string|null $payable_id
 * @property ?CarbonInterface $expires_at
 * @property ?string $settlement_transaction_id
 * @property ?string $instrument
 * @property int $refunded_amount
 * @property ?int $net_amount
 * @property ?CarbonInterface $settled_at
 * @property ?string $payment_link_id
 */
class Transaction extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = [
        'status' => PaymentStatus::class,
        'customer' => Payload::class,
        'meta' => Payload::class,
        'request_payload' => Payload::class,
        'callback_payload' => Payload::class,
        'verify_payload' => Payload::class,
        'attempts' => 'integer',
        'amount' => 'integer',
        'fee' => 'integer',
        'next_recheck_at' => 'datetime',
        'verified_at' => 'datetime',
        'paid_at' => 'datetime',
        'expires_at' => 'datetime',
        'refunded_amount' => 'integer',
        'net_amount' => 'integer',
        'settled_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('epay.persistence.table', 'epay_transactions');
    }

    public function getConnectionName(): ?string
    {
        return config('epay.persistence.connection') ?: parent::getConnectionName();
    }

    /** @return MorphTo<Model, $this> */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'transaction_id');
    }

    public function money(): Money
    {
        return Money::paisa($this->amount, $this->currency);
    }

    /**
     * What a driver needs to ask the provider about this payment again, without the customer's return.
     *
     * @return array<string, mixed>
     */
    public function verifyContext(): array
    {
        return ($this->meta['verify_with'] ?? []) + [
            'provider_reference' => $this->provider_reference,
            'started_at' => $this->getAttribute('created_at'),
            'qr' => isset($this->meta['qr']),
        ];
    }

    public function isCompleted(): bool
    {
        return $this->status === PaymentStatus::Completed;
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /**
     * Forward-only transition. Returns false (and does nothing) when the move is not allowed.
     */
    public function transitionTo(PaymentStatus $next, bool $throw = false): bool
    {
        if ($this->status === $next) {
            return true;
        }
        if (! $this->status->canTransitionTo($next)) {
            if ($throw) {
                throw InvalidTransitionException::for($this->reference, $this->status, $next);
            }

            return false;
        }
        $this->status = $next;

        return true;
    }

    /**
     * @param  Builder<self>  $q
     * @return Builder<self>
     */
    public function scopePending(Builder $q): Builder
    {
        return $q->whereIn('status', [PaymentStatus::Initiated->value, PaymentStatus::Pending->value, PaymentStatus::Ambiguous->value, PaymentStatus::NotFound->value]);
    }

    /**
     * @param  Builder<self>  $q
     * @return Builder<self>
     */
    public function scopeDueForRecheck(Builder $q): Builder
    {
        return $this->scopePending($q)->where('next_recheck_at', '<=', now());
    }

    /**
     * Open payments with no automatic check left.
     *
     * @param  Builder<self>  $q
     * @return Builder<self>
     */
    public function scopeNeedsReview(Builder $q): Builder
    {
        return $this->scopePending($q)->whereNull('next_recheck_at');
    }

    /**
     * @param  Builder<self>  $q
     * @return Builder<self>
     */
    public function scopeReference(Builder $q, string $reference): Builder
    {
        return $q->where('reference', $reference);
    }
}
