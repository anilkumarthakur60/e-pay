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

    /** @param bool $force check even when the automatic checks are used up, because someone asked for it */
    public function __construct(public readonly string $reference, public readonly bool $force = false) {}

    public function handle(EPayManager $manager, TransactionRecorder $recorder): void
    {
        $tx = Transaction::reference($this->reference)->first();
        if (! $tx || ! $tx->status->needsRecheck()) {
            return;
        }

        $limit = count($recorder->backoff($tx->driver));
        if ($tx->attempts >= $limit && ! $this->force) {
            $recorder->markUnresolved($tx->reference);

            return;
        }

        try {
            $driver = $manager->driver($tx->driver, $tx->merchant);
            $manager->assertSameMode($tx, $driver);
            $result = $manager->ask($tx->driver, 'verify', $tx->reference, $tx->merchant, fn () => $driver->verify($tx->reference, $tx->money(), ['provider_reference' => $tx->provider_reference]));
        } catch (Throwable $e) {
            report($e);
            $result = new PaymentResult(PaymentStatus::Pending, $tx->provider, $tx->reference, $tx->provider_reference, $tx->money(), message: $e->getMessage());
        }

        $tx = $recorder->recordResult($result, $tx->driver, 'recheck');
        if ($tx && $tx->status->needsRecheck() && $tx->attempts >= $limit) {
            $recorder->markUnresolved($tx->reference);
        }
    }

    public function uniqueId(): string
    {
        return $this->reference.($this->force ? ':force' : '');
    }
}
