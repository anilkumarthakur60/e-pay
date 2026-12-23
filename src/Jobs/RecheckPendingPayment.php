<?php

namespace Anil\EPay\Jobs;

use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\TransactionRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RecheckPendingPayment implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Releases the lock if a queued job is lost, so later checks are not blocked forever. */
    public int $uniqueFor = 172800;

    public function __construct(public readonly string $reference) {}

    public function handle(EPayManager $manager, TransactionRecorder $recorder): void
    {
        $tx = Transaction::reference($this->reference)->first();
        if (! $tx || ! $tx->status->needsRecheck()) {
            return;
        }

        $limit = count($recorder->backoff($tx->driver));
        if ($tx->attempts >= $limit) {
            $this->giveUp($tx, $recorder);

            return;
        }

        try {
            $driver = $manager->driver($tx->driver);
            $manager->assertSameMode($tx, $driver);
            $result = $driver->verify($tx->reference, $tx->money(), ['provider_reference' => $tx->provider_reference]);
        } catch (Throwable $e) {
            report($e);
            $result = new PaymentResult(PaymentStatus::Pending, $tx->provider, $tx->reference, $tx->provider_reference, $tx->money(), message: $e->getMessage());
        }

        $tx = $recorder->recordResult($result, $tx->driver, 'recheck');
        if ($tx && $tx->status->needsRecheck() && $tx->attempts >= $limit) {
            $this->giveUp($tx, $recorder);
        }
    }

    protected function giveUp(Transaction $tx, TransactionRecorder $recorder): void
    {
        $recorder->recordResult(new PaymentResult(
            PaymentStatus::Ambiguous,
            $tx->provider,
            $tx->reference,
            $tx->provider_reference,
            verified: false,
            message: 'Recheck attempts exhausted; manual review required',
        ), $tx->driver);
    }

    public function uniqueId(): string
    {
        return $this->reference;
    }
}
