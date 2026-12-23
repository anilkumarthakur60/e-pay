<?php

namespace Anil\EPay\Support;

use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/** Totals per provider for payments started since a moment. */
class PaymentReport
{
    public function __construct(protected ProviderHealth $health) {}

    /** @return array{providers: array<int, array<string, mixed>>, failures: array<int, array{driver: string, mode: ?string, reason: string, count: int}>} */
    public function since(CarbonInterface $since, ?string $mode = null, ?string $merchant = null): array
    {
        $payments = fn (): Builder => Transaction::query()->where('created_at', '>=', $since)
            ->when($mode !== null, fn (Builder $q) => $q->where('mode', $mode))
            ->when($merchant !== null, fn (Builder $q) => $q->where('merchant', $merchant));

        $rows = $payments()->toBase()->groupBy('driver', 'mode', 'currency', 'status')->orderBy('driver')->orderBy('mode')->orderBy('currency')
            ->selectRaw('driver, mode, currency, status, count(*) as payments, sum(amount) as amount, sum(refunded_amount) as refunded, min(created_at) as oldest')->get();
        $review = $payments()->needsReview()->toBase()->groupBy('driver', 'mode', 'currency')
            ->selectRaw('driver, mode, currency, count(*) as payments')->get()->keyBy(fn ($row) => "{$row->driver}|{$row->mode}|{$row->currency}");

        $providers = [];
        foreach ($rows->groupBy(fn ($row) => "{$row->driver}|{$row->mode}|{$row->currency}") as $key => $group) {
            $count = fn (PaymentStatus ...$statuses) => (int) $group->whereIn('status', array_column($statuses, 'value'))->sum('payments');
            $first = $group->firstOrFail();
            $paid = $count(...PaymentStatus::paid());
            $total = (int) $group->sum('payments');
            $open = $group->filter(fn ($row) => PaymentStatus::from($row->status)->needsRecheck());
            $finished = $total - (int) $open->sum('payments');
            $oldest = $open->min('oldest');

            $providers[] = [
                'driver' => $first->driver,
                'mode' => $first->mode,
                'currency' => $first->currency,
                'payments' => $total,
                'paid' => $paid,
                'failed' => $count(PaymentStatus::Failed),
                'cancelled' => $count(PaymentStatus::Cancelled),
                'expired' => $count(PaymentStatus::Expired),
                'open' => (int) $open->sum('payments'),
                'needs_review' => (int) ($review[$key]->payments ?? 0),
                // Open payments have no outcome yet, so they do not count against the provider.
                'success_rate' => $finished === 0 ? null : round($paid / $finished * 100, 1),
                'paid_amount' => Money::paisa((int) $group->whereIn('status', array_column(PaymentStatus::paid(), 'value'))->sum('amount'))->toDecimalString(),
                'refunded_amount' => Money::paisa((int) $group->sum('refunded'))->toDecimalString(),
                'oldest_open_minutes' => $oldest === null ? null : (int) now()->parse($oldest)->diffInMinutes(now()),
                'hidden' => $this->health->isHidden($first->driver, $merchant),
            ];
        }

        $failures = $payments()->toBase()->whereIn('status', [PaymentStatus::Failed->value, PaymentStatus::Expired->value])
            ->groupBy('driver', 'mode', 'failure_reason')->selectRaw('driver, mode, failure_reason, count(*) as payments')
            ->orderByRaw('count(*) desc')->orderBy('driver')->limit(10)->get()
            ->map(fn ($row) => ['driver' => $row->driver, 'mode' => $row->mode, 'reason' => $row->failure_reason ?: 'No reason given', 'count' => (int) $row->payments])->all();

        return ['providers' => $providers, 'failures' => $failures];
    }
}
