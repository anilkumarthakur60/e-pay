<?php

namespace Anil\EPay\Support;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Events\DuplicatePayment;
use Anil\EPay\Events\PaymentCancelled;
use Anil\EPay\Events\PaymentFailed;
use Anil\EPay\Events\PaymentInitiated;
use Anil\EPay\Events\PaymentPending;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Events\QrStatusChanged;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\ReferenceAlreadyUsedException;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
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

            if ($this->config->get('queue.default') !== 'sync') {
                RecheckPendingPayment::dispatch($tx->reference)
                    ->onQueue($this->config->get('epay.recheck.queue', 'default'))
                    ->delay(now()->addMinute());
            }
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
        $tx = null;
        $changed = true;
        $duplicate = false;

        if ($this->enabled()) {
            [$tx, $changed, $duplicate] = DB::transaction(function () use ($result, $driverName, $source) {
                $tx = Transaction::reference($result->reference)->lockForUpdate()->first();
                if (! $tx) {
                    return [null, false, false];
                }

                if ($result->status === PaymentStatus::Completed
                    && ($result->meta['amount_unverified'] ?? false) === true) {
                    $result = $result->with([
                        'status' => PaymentStatus::Ambiguous,
                        'verified' => false,
                        'amount' => null,
                        'message' => 'Provider confirmed success but did not confirm the paid amount.',
                    ]);
                }

                if ($driverName && $tx->driver !== $driverName) {
                    throw new EPayException(
                        "Callback for payment [{$result->reference}] used driver [{$driverName}], but it was started by [{$tx->driver}]."
                    );
                }

                if ($result->verified && $result->amount) {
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
                if (! $moved) {
                    $tx->verify_payload = Redactor::redact($result->raw);
                    $tx->attempts++;
                    $tx->save();

                    return [$tx, false, $duplicate];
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
                $tx->attempts++;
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
                DB::table('epay_status_history')->insert([
                    'id' => (string) Str::ulid(),
                    'transaction_id' => $tx->id,
                    'from_status' => $previous->value,
                    'to_status' => $tx->status->value,
                    'source' => $source,
                    'created_at' => now(),
                ]);

                return [$tx, $changed, $duplicate];
            });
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

        return $tx;
    }

    protected function fire(PaymentResult $result, ?Transaction $tx): void
    {
        match ($result->status) {
            PaymentStatus::Completed => event(new PaymentSucceeded($result, $tx)),
            PaymentStatus::Failed, PaymentStatus::Expired => event(new PaymentFailed($result, $tx)),
            PaymentStatus::Cancelled => event(new PaymentCancelled($result, $tx)),
            PaymentStatus::Pending, PaymentStatus::Ambiguous, PaymentStatus::Initiated => $this->schedule($result, $tx),
            default => null,
        };
    }

    protected function schedule(PaymentResult $result, ?Transaction $tx): void
    {
        event(new PaymentPending($result, $tx));
        if ($tx) {
            RecheckPendingPayment::dispatch($tx->reference)
                ->onQueue($this->config->get('epay.recheck.queue', 'default'))
                ->delay($tx->next_recheck_at ?? now()->addMinute());
        }
    }

    protected function nextRecheck(int $attempts, ?string $driver = null): ?CarbonInterface
    {
        $backoff = $driver
            ? $this->config->get("epay.recheck.drivers.$driver", $this->config->get('epay.recheck.backoff_minutes', [1, 5, 15, 60, 360, 1440]))
            : $this->config->get('epay.recheck.backoff_minutes', [1, 5, 15, 60, 360, 1440]);
        if ($attempts > count($backoff)) {
            return null; // exhausted; job will mark expired
        }

        return now()->addMinutes($backoff[max(0, $attempts - 1)]);
    }
}
