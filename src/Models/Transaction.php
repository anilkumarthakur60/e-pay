<?php

namespace Anil\EPay\Models;

use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\InvalidTransitionException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $id
 * @property string $driver
 * @property Provider $provider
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
 * @property ?CarbonInterface $next_recheck_at
 * @property ?CarbonInterface $verified_at
 * @property ?CarbonInterface $paid_at
 */
class Transaction extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = [
        'provider' => Provider::class,
        'status' => PaymentStatus::class,
        'customer' => 'array',
        'meta' => 'array',
        'request_payload' => 'array',
        'callback_payload' => 'array',
        'verify_payload' => 'array',
        'attempts' => 'integer',
        'amount' => 'integer',
        'fee' => 'integer',
        'next_recheck_at' => 'datetime',
        'verified_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('epay.persistence.table', 'epay_transactions');
    }

    public function getConnectionName(): ?string
    {
        return config('epay.persistence.connection') ?: parent::getConnectionName();
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function money(): Money
    {
        return Money::paisa($this->amount, $this->currency);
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

    public function scopePending(Builder $q): Builder
    {
        return $q->whereIn('status', [PaymentStatus::Initiated->value, PaymentStatus::Pending->value, PaymentStatus::Ambiguous->value]);
    }

    public function scopeDueForRecheck(Builder $q): Builder
    {
        return $this->scopePending($q)->where(fn ($w) => $w->whereNull('next_recheck_at')->orWhere('next_recheck_at', '<=', now()));
    }

    public function scopeReference(Builder $q, string $reference): Builder
    {
        return $q->where('reference', $reference);
    }
}
