<?php

namespace Anil\EPay\Concerns;

use Anil\EPay\Models\Transaction;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasPayments
{
    /** @return MorphMany<Transaction, $this> */
    public function payments(): MorphMany
    {
        return $this->morphMany(Transaction::class, 'payable');
    }

    public function latestPayment(): ?Transaction
    {
        return $this->payments()->latest('created_at')->first();
    }

    public function isPaid(): bool
    {
        return (bool) $this->payments()->where('status', 'completed')->exists();
    }
}
