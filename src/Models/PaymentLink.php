<?php

namespace Anil\EPay\Models;

use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An address you can send to a customer to collect one payment. Create it with EPay::paymentLink().
 *
 * @property string $id
 * @property string $code
 * @property int $amount
 * @property string $currency
 * @property ?string $description
 * @property ?string $merchant
 * @property ?CarbonInterface $expires_at
 * @property ?CarbonInterface $cancelled_at
 */
class PaymentLink extends Model
{
    use HasUlids;

    protected $table = 'epay_payment_links';

    protected $guarded = [];

    protected $casts = ['amount' => 'integer', 'expires_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function getConnectionName(): ?string
    {
        return config('epay.persistence.connection') ?: parent::getConnectionName();
    }

    /** @return MorphTo<Model, $this> */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<Transaction, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Transaction::class, 'payment_link_id');
    }

    public function money(): Money
    {
        return Money::paisa($this->amount, $this->currency);
    }

    public function url(): string
    {
        return route('epay.pay.show', $this->code);
    }

    /** Also true after a refund: the link has done its job and does not open again. */
    public function wasPaid(): bool
    {
        return $this->payments()->whereIn('status', PaymentStatus::paid())->exists();
    }

    public function isOpen(): bool
    {
        return $this->cancelled_at === null && ! $this->expires_at?->isPast() && ! $this->wasPaid();
    }

    /** Stop new payments. One the customer has already started can still complete. */
    public function cancel(): void
    {
        $this->forceFill(['cancelled_at' => now()])->save();
    }
}
