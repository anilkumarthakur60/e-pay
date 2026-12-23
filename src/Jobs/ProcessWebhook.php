<?php

namespace Anil\EPay\Jobs;

use Anil\EPay\Events\CallbackRejected;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Models\Webhook;
use Anil\EPay\Support\WebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Carries only the stored webhook's id, so no customer data is written to the queue. */
class ProcessWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 300];

    public function __construct(public readonly string $webhookId) {}

    public function handle(WebhookProcessor $processor): void
    {
        $webhook = Webhook::find($this->webhookId);
        if ($webhook && ! $webhook->isPruned()) {
            try {
                $processor->process($webhook);
            } catch (EPayException $e) {
                if ($this->attempts() === 1) {
                    CallbackRejected::report($e, $webhook->driver, 'webhook', $webhook->reference, $webhook->headers['merchant'] ?? null);
                }

                throw $e;
            }
        }
    }
}
