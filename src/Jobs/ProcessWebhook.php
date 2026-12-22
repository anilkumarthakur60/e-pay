<?php

namespace Anil\EPay\Jobs;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\EPayManager;
use Anil\EPay\Support\TransactionRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly string $driver,
        public readonly array $payload,
    ) {}

    public function handle(EPayManager $manager, TransactionRecorder $recorder): void
    {
        $gateway = $manager->driver($this->driver);
        if (! $gateway instanceof SupportsWebhook) {
            return;
        }

        $request = Request::create('/', 'POST', $this->payload);
        $result = $gateway->handleWebhook($request);
        $verified = $result->verified
            ? $result
            : $gateway->verify($result->reference, null, ['provider_reference' => $result->providerReference, 'webhook' => $this->payload]);
        $recorder->recordCallback($result->reference, $this->payload);
        $recorder->recordResult($verified, $this->driver, 'webhook');
    }
}
