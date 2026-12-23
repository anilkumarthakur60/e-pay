<?php

namespace Anil\EPay\Support;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\DTO\RefundResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\RefundStatus;
use Anil\EPay\Events\DuplicatePayment;
use Anil\EPay\Events\PaymentCancelled;
use Anil\EPay\Events\PaymentFailed;
use Anil\EPay\Events\PaymentInitiated;
use Anil\EPay\Events\PaymentPending;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Events\QrStatusChanged;
use Anil\EPay\Events\RefundProcessed;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\ReferenceAlreadyUsedException;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Bridges drivers to persistence + events. Every state change goes through here so
 * the forward-only transition rule and "fire events once" rule live in a single place.
 */
class TransactionRecorder
{
    public function __construct(protected Repository $config) {}

    public function enabled(): bool
    {
        return (bool) $this->config->get('epay.persistence.enabled', true);
    }

    public function recordInitiated(string $driverName, PaymentGateway $gateway, PaymentRequest $request, ?string $providerReference = null, mixed $payable = null): ?Transaction
    {
        $result = new PaymentResult(PaymentStatus::Initiated, $gateway->name(), $request->reference, $providerReference, $request->totalAmount());
        $tx = null;

        if ($this->enabled()) {
            $existing = Transaction::reference($request->reference)->lockForUpdate()->first();
            if ($existing) {
                throw ReferenceAlreadyUsedException::for($request->reference);
            }

            $tx = Transaction::create([
                'reference' => $request->reference,
                'driver' => $driverName,
                'provider' => $gateway->name(),
                'mode' => $gateway->mode()->value,
                'provider_reference' => $providerReference,
                'amount' => $request->totalAmount()->paisa,
                'currency' => $request->amount->currency,
                'status' => PaymentStatus::Initiated,
                'description' => $request->description,
                'customer' => $request->customer?->toArray(),
                'meta' => $request->meta,
                'request_payload' => Redactor::redact($request->toArray()),
                'payable_type' => $payable ? $payable->getMorphClass() : null,
                'payable_id' => $payable?->getKey(),
            ]);

            $this->queueRecheck($tx, now()->addMinutes($this->backoff($driverName)[0] ?? 1));
        }

        event(new PaymentInitiated($result, $tx));

        return $tx;
    }

    public function recordCallback(string $reference, array $payload): ?Transaction
    {
        if (! $this->enabled()) {
            return null;
        }
        $tx = Transaction::reference($reference)->first();
        if ($tx) {
            $tx->callback_payload = Redactor::redact($payload);
            $tx->save();
        }

        return $tx;
    }

    /**
     * Apply a verified result. Returns the transaction (if persistence enabled)
     * and fires the appropriate event exactly once per transition.
     */
    public function recordResult(PaymentResult $result, ?string $driverName = null, string $source = 'manual'): ?Transaction
    {
        $result = $this->normalize($result);
        $tx = null;
        $changed = true;
        $duplicate = false;
        $refund = null;

        if ($this->enabled()) {
            [$tx, $changed, $duplicate, $refund] = $this->connection()->transaction(function () use ($result, $driverName, $source) {
                $tx = Transaction::reference($result->reference)->lockForUpdate()->first();
                if (! $tx) {
                    return [null, false, false, null];
                }

                if ($driverName && $tx->driver !== $driverName) {
                    throw new EPayException(
                        "Callback for payment [{$result->reference}] used driver [{$driverName}], but it was started by [{$tx->driver}]."
                    );
                }

                if (in_array($result->status, [PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded], true)) {
                    $refund = $this->applyProviderRefund($tx, $result, $source);

                    return [$tx, $refund !== null, false, $refund];
                }

                if ($result->status === PaymentStatus::Completed && $result->amount) {
                    if ($result->amount->paisa !== $tx->amount || $result->amount->currency !== $tx->currency) {
                        throw new AmountMismatchException($tx->money(), $result->amount, $tx->reference);
                    }
                }

                $previous = $tx->status;
                $duplicate = $result->status === PaymentStatus::Completed
                    && $result->verified
                    && $tx->payable_type
                    && Transaction::query()
                        ->where('id', '!=', $tx->id)
                        ->where('payable_type', $tx->payable_type)
                        ->where('payable_id', $tx->payable_id)
                        ->where('status', PaymentStatus::Completed)
                        ->exists();
                $moved = $tx->transitionTo($result->status);
                $changed = $moved && $previous !== $result->status;
                // Only scheduled checks use up attempts; otherwise page refreshes could exhaust them.
                if ($source === 'recheck') {
                    $tx->attempts++;
                }
                if (! $moved) {
                    $tx->verify_payload = Redactor::redact($result->raw);
                    $tx->save();

                    return [$tx, false, $duplicate, null];
                }

                $tx->provider_reference = $result->providerReference ?? $tx->provider_reference;
                $settlementId = $result->meta['settlement_transaction_id']
                    ?? $result->meta['gateway_transaction_id']
                    ?? $result->meta['transaction_id']
                    ?? null;
                if (is_scalar($settlementId)) {
                    $tx->settlement_transaction_id = (string) $settlementId;
                }
                $instrument = $result->meta['instrument'] ?? $result->meta['channel'] ?? null;
                if (is_scalar($instrument)) {
                    $tx->instrument = (string) $instrument;
                }
                $tx->fee = $result->fee ? $result->fee->paisa : $tx->fee;
                $tx->verify_payload = Redactor::redact($result->raw);
                if ($result->status === PaymentStatus::Completed && ! $result->amount) {
                    $tx->meta = array_merge($tx->meta ?? [], ['amount_unverified' => true]);
                }
                if ($result->verified) {
                    $tx->verified_at = now();
                }
                if ($result->status === PaymentStatus::Completed) {
                    $tx->paid_at = $result->paidAt ?? now();
                }
                if (in_array($result->status, [PaymentStatus::Failed, PaymentStatus::Expired], true)) {
                    $tx->failure_reason = $result->message;
                }
                if ($result->status->needsRecheck()) {
                    $tx->next_recheck_at = $this->nextRecheck($tx->attempts, $tx->driver);
                    if ($tx->expires_at && $tx->next_recheck_at && $tx->next_recheck_at->greaterThan($tx->expires_at)) {
                        $tx->next_recheck_at = $tx->expires_at;
                    }
                } else {
                    $tx->next_recheck_at = null;
                }
                $tx->save();
                $this->recordHistory($tx, $previous, $source);

                return [$tx, $changed, $duplicate, null];
            });
        }

        if ($refund) {
            event(new RefundProcessed($refund, $tx));
        }
        if ($duplicate) {
            event(new DuplicatePayment($result, $tx));
        }
        if ($changed) {
            $this->fire($result, $tx);
            if ($tx) {
                event(new QrStatusChanged($tx->reference, $tx->status));
            }
        }

        if ($tx && $tx->status->needsRecheck() && $tx->next_recheck_at) {
            $this->queueRecheck($tx);
        }

        return $tx;
    }

    /**
     * Record a refund made at the provider. Returns null when it adds nothing new. A provider that reports a
     * partial refund does not say how much, so that case is flagged until recordManualRefund() supplies the amount.
     */
    protected function applyProviderRefund(Transaction $tx, PaymentResult $result, string $source): ?RefundResult
    {
        $tx->verify_payload = Redactor::redact($result->raw);
        $previous = $tx->status;
        $open = Refund::where('transaction_id', $tx->id)->whereIn('status', [RefundStatus::Pending, RefundStatus::Unknown]);
        $isFull = $result->status === PaymentStatus::Refunded && (! $result->amount || $result->amount->equals($tx->money()));
        $isNews = $isFull
            ? $previous !== PaymentStatus::Refunded
            : $tx->refunded_amount === 0 && ! isset($tx->meta['refund_amount_unknown']) && ! $open->exists();

        if (! $isNews || ! $tx->transitionTo($isFull ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded)) {
            $tx->save();

            return null;
        }

        $amount = null;
        if ($isFull) {
            $amount = Money::paisa($tx->amount - $tx->refunded_amount, $tx->currency);
            $missing = $amount->paisa - (int) $open->sum('amount');
            $open->update(['status' => RefundStatus::Completed, 'refunded_at' => now()]);
            if ($missing > 0) {
                Refund::create([
                    'transaction_id' => $tx->id,
                    'amount' => $missing,
                    'currency' => $tx->currency,
                    'status' => RefundStatus::Completed,
                    'reason' => 'Reported by the provider',
                    'refunded_at' => now(),
                ]);
            }
            $tx->refunded_amount = $tx->amount;
            $tx->meta = $tx->meta === null ? null : Arr::except($tx->meta, ['refund_amount_unknown']);
        } else {
            $tx->meta = array_merge($tx->meta ?? [], ['refund_amount_unknown' => true]);
        }
        $tx->next_recheck_at = null;
        $tx->verified_at = now();
        $tx->save();
        $this->recordHistory($tx, $previous, $source);

        return new RefundResult(true, $tx->provider, $tx->reference, null, $amount, 'Reported by the provider', $result->raw);
    }

    public function recordHistory(Transaction $tx, PaymentStatus $from, string $source): void
    {
        $this->connection()->table('epay_status_history')->insert([
            'id' => (string) Str::ulid(),
            'transaction_id' => $tx->id,
            'from_status' => $from->value,
            'to_status' => $tx->status->value,
            'source' => $source,
            'created_at' => now(),
        ]);
    }

    /** The connection the payment tables live on; row locks only work inside its transactions. */
    public function connection(): Connection
    {
        return DB::connection($this->config->get('epay.persistence.connection'));
    }

    protected function fire(PaymentResult $result, ?Transaction $tx): void
    {
        match ($result->status) {
            PaymentStatus::Completed => event(new PaymentSucceeded($result, $tx)),
            PaymentStatus::Failed, PaymentStatus::Expired => event(new PaymentFailed($result, $tx)),
            PaymentStatus::Cancelled => event(new PaymentCancelled($result, $tx)),
            PaymentStatus::Pending, PaymentStatus::Ambiguous, PaymentStatus::Initiated, PaymentStatus::NotFound => event(new PaymentPending($result, $tx)),
            default => null,
        };
    }

    /**
     * A payment only counts as completed or refunded when verified, and a completed one only when the provider either reported the amount
     * or is known to report none (meta['amount_unverified']). Anything else stays open for a recheck.
     */
    public function normalize(PaymentResult $result): PaymentResult
    {
        $isRefund = in_array($result->status, [PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded], true);
        if ($result->status !== PaymentStatus::Completed && ! $isRefund) {
            return $result;
        }
        $amountKnown = $isRefund || $result->amount || ($result->meta['amount_unverified'] ?? false) === true;
        if ($result->verified && $amountKnown) {
            return $result;
        }

        return $result->with([
            'status' => PaymentStatus::Ambiguous,
            'verified' => false,
            'message' => $result->verified
                ? 'Provider confirmed success but did not report the paid amount.'
                : 'Success was reported but not verified with the provider.',
        ]);
    }

    /** Queue the next check. A sync queue would run it immediately and loop, so epay:recheck covers that case. */
    public function queueRecheck(Transaction $tx, ?CarbonInterface $at = null): void
    {
        if (! $tx->status->needsRecheck() || Queue::connection() instanceof SyncQueue) {
            return;
        }
        RecheckPendingPayment::dispatch($tx->reference)
            ->onQueue($this->config->get('epay.recheck.queue', 'default'))
            ->delay($at ?? $tx->next_recheck_at ?? now()->addMinute());
    }

    /** @return array<int, int> minutes before each check */
    public function backoff(?string $driver = null): array
    {
        $default = $this->config->get('epay.recheck.backoff_minutes', [1, 5, 15, 60, 360, 1440]);

        return array_values($driver ? $this->config->get("epay.recheck.drivers.$driver", $default) : $default);
    }

    /** @param int $attempts checks already made; null when they are used up */
    protected function nextRecheck(int $attempts, ?string $driver = null): ?CarbonInterface
    {
        $minutes = $this->backoff($driver)[$attempts] ?? null;

        return $minutes === null ? null : now()->addMinutes($minutes);
    }
}
