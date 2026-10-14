<?php

namespace Anil\EPay\Support;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Events\PaymentCancelled;
use Anil\EPay\Events\PaymentFailed;
use Anil\EPay\Events\PaymentInitiated;
use Anil\EPay\Events\PaymentPending;
use Anil\EPay\Events\PaymentSucceeded;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository;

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
            $tx = Transaction::updateOrCreate(['reference' => $request->reference], [
                'driver' => $driverName,
                'provider' => $gateway->name(),
                'provider_reference' => $providerReference,
                'amount' => $request->totalAmount()->paisa,
                'currency' => $request->amount->currency,
                'status' => PaymentStatus::Initiated,
                'description' => $request->description,
                'customer' => $request->customer?->toArray(),
                'meta' => $request->meta,
                'request_payload' => Redactor::redact($request->toArray()),
                'payable_type' => $payable ? $payable::class : null,
                'payable_id' => $payable?->getKey(),
            ]);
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
    public function recordResult(PaymentResult $result, ?string $driverName = null): ?Transaction
    {
        $tx = null;
        $changed = true;

        if ($this->enabled()) {
            $tx = Transaction::reference($result->reference)->first();
            if (! $tx) {
                $tx = new Transaction([
                    'reference' => $result->reference,
                    'driver' => $driverName ?? $result->provider->value,
                    'provider' => $result->provider,
                    'amount' => $result->amount ? $result->amount->paisa : 0,
                    'currency' => $result->amount ? $result->amount->currency : 'NPR',
                    'status' => PaymentStatus::Initiated,
                ]);
            }

            $previous = $tx->status;
            $moved = $tx->transitionTo($result->status);
            $changed = $moved && $previous !== $result->status;
            if (! $moved) {
                // Illegal backwards move: ignore but keep an audit trail.
                $tx->verify_payload = Redactor::redact($result->raw);
                $tx->attempts++;
                $tx->save();

                return $tx;
            }

            $tx->provider_reference = $result->providerReference ?? $tx->provider_reference;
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
                $tx->next_recheck_at = $this->nextRecheck($tx->attempts);
            } else {
                $tx->next_recheck_at = null;
            }
            $tx->save();
        }

        if ($changed) {
            $this->fire($result, $tx);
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

    protected function nextRecheck(int $attempts): ?CarbonInterface
    {
        $backoff = $this->config->get('epay.recheck.backoff_minutes', [1, 5, 15, 60, 360, 1440]);
        if ($attempts > count($backoff)) {
            return null; // exhausted; job will mark expired
        }

        return now()->addMinutes($backoff[max(0, $attempts - 1)]);
    }
}
