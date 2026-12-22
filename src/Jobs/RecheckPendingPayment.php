<?php

namespace Anil\EPay\Jobs;

use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\TransactionRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RecheckPendingPayment implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly string $reference) {}

    public function handle(EPayManager $manager, TransactionRecorder $recorder): void
    {
        $tx = Transaction::reference($this->reference)->first();
        if (! $tx || ! $tx->status->needsRecheck()) {
            return;
        }

        $backoff = config('epay.recheck.backoff_minutes', [1, 5, 15, 60, 360, 1440]);
        if ($tx->attempts >= count($backoff) + 1) {
            $recorder->recordResult(new PaymentResult(PaymentStatus::Ambiguous, $tx->provider, $tx->reference, $tx->provider_reference, $tx->money(), verified: false, message: 'Recheck attempts exhausted; manual review required'), $tx->driver, 'recheck');

            return;
        }

        try {
            $driver = $manager->driver($tx->driver);
            $result = $driver->verify($tx->reference, $tx->money(), ['provider_reference' => $tx->provider_reference]);
        } catch (Throwable $e) {
            report($e);
            $result = new PaymentResult(PaymentStatus::Pending, $tx->provider, $tx->reference, $tx->provider_reference, $tx->money(), message: $e->getMessage());
        }

        $recorder->recordResult($result, $tx->driver, 'recheck');
    }

    public function uniqueId(): string
    {
        return $this->reference;
    }
}
