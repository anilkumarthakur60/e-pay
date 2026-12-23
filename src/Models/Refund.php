<?php

namespace Anil\EPay\Models;

use Anil\EPay\Casts\Payload;
use Anil\EPay\Enums\RefundStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $transaction_id
 * @property ?string $provider_reference
 * @property int $amount
 * @property string $currency
 * @property RefundStatus $status
 * @property ?string $reason
 * @property ?string $failure_reason
 * @property ?array $response_payload
 * @property ?CarbonInterface $refunded_at
 */
class Refund extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = [
        'status' => RefundStatus::class,
        'amount' => 'integer',
        'refunded_at' => 'datetime',
        'response_payload' => Payload::class,
    ];

    public function getTable(): string
    {
        return config('epay.persistence.refunds_table', 'epay_refunds');
    }

    public function getConnectionName(): ?string
    {
        return config('epay.persistence.connection') ?: parent::getConnectionName();
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_id');
    }
}
