<?php

namespace Anil\EPay\Support;

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\SettlementRow;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/** Compares stored payments with what a provider says it settled. It never changes a payment's status. */
class Reconciler
{
    /**
     * Problems: unknown (not stored here), not_paid (stored but not paid), amount, duplicate (listed twice)
     * and not_in_file (paid here between $from and $to but not listed).
     *
     * @param  iterable<SettlementRow>  $rows
     * @return array{matched: int, recorded: int, problems: array<int, array{problem: string, reference: ?string, line: ?int, stored: ?string, reported: ?string}>}
     */
    public function compare(string $driver, string $mode, iterable $rows, ?CarbonInterface $from = null, ?CarbonInterface $to = null, ?string $merchant = null, bool $record = false): array
    {
        $payments = fn (): Builder => Transaction::query()->where('driver', $driver)->where('mode', $mode)
            ->when($merchant === null, fn (Builder $q) => $q->whereNull('merchant'), fn (Builder $q) => $q->where('merchant', $merchant));

        $problems = $seen = [];
        $matched = $recorded = 0;
        foreach ($rows as $row) {
            $tx = $this->find($payments, $row);
            $problem = match (true) {
                $tx === null => 'unknown',
                isset($seen[$tx->id]) => 'duplicate',
                ! in_array($tx->status, PaymentStatus::paid(), true) => 'not_paid',
                $tx->amount !== $row->amount->paisa => 'amount',
                default => null,
            };
            if ($tx) {
                $seen[$tx->id] = true;
            }
            if ($problem !== null) {
                $problems[] = $this->problem($problem, $tx->reference ?? $row->reference ?? $row->providerReference, $row->line, $tx?->money(), $row->amount);

                continue;
            }
            $matched++;
            if ($record && $this->record($tx, $row)) {
                $recorded++;
            }
        }

        if ($from !== null && $to !== null) {
            foreach ($payments()->whereIn('status', PaymentStatus::paid())->where('paid_at', '>=', $from)->where('paid_at', '<', $to)->lazyById(500) as $tx) {
                if (! isset($seen[$tx->id])) {
                    $problems[] = $this->problem('not_in_file', $tx->reference, null, $tx->money(), null);
                }
            }
        }

        return ['matched' => $matched, 'recorded' => $recorded, 'problems' => $problems];
    }

    /** @param \Closure(): Builder<Transaction> $payments */
    protected function find(\Closure $payments, SettlementRow $row): ?Transaction
    {
        $tx = $row->reference === null ? null : $payments()->where('reference', $row->reference)->first();
        if ($tx || $row->providerReference === null) {
            return $tx;
        }

        return $payments()->where(fn (Builder $q) => $q->where('provider_reference', $row->providerReference)
            ->orWhere('settlement_transaction_id', $row->providerReference))->first();
    }

    protected function record(Transaction $tx, SettlementRow $row): bool
    {
        $net = $row->net ?? ($row->fee && $row->fee->paisa <= $row->amount->paisa ? $row->amount->subtract($row->fee) : null);
        $values = array_filter(['fee' => $row->fee?->paisa, 'net_amount' => $net?->paisa, 'settled_at' => $row->settledAt], fn ($value) => $value !== null);
        if ($values === []) {
            return false;
        }

        return $tx->forceFill($values)->save();
    }

    /** @return array{problem: string, reference: ?string, line: ?int, stored: ?string, reported: ?string} */
    private function problem(string $problem, ?string $reference, ?int $line, ?Money $stored, ?Money $reported): array
    {
        return ['problem' => $problem, 'reference' => $reference, 'line' => $line, 'stored' => $stored?->toDecimalString(), 'reported' => $reported?->toDecimalString()];
    }
}
