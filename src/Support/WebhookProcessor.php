<?php

namespace Anil\EPay\Support;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Models\Webhook;
use Illuminate\Http\Request;
use Throwable;

/** Applies a webhook to its payment. Shared by the route, the queue job and epay:webhook-replay. */
class WebhookProcessor
{
    public function __construct(
        protected EPayManager $manager,
        protected TransactionRecorder $recorder,
    ) {}

    /** Process a stored delivery and save the outcome on it. Returns the body to answer with. */
    public function process(Webhook $webhook, ?Request $request = null): array
    {
        try {
            [$status, $response] = $this->handle($webhook->driver, $request ?? $webhook->toRequest(), $webhook->headers['merchant'] ?? null);
        } catch (Throwable $e) {
            $webhook->update(['status' => Webhook::FAILED, 'response_payload' => ['ok' => false, 'message' => $e->getMessage()]]);

            throw $e;
        }
        $webhook->update(['status' => $status, 'response_payload' => $response]);

        return $response;
    }

    /** @return array{0: string, 1: array} the payment status and the body to answer with */
    public function handle(string $driver, Request $request, ?string $merchant = null): array
    {
        $gateway = $this->manager->driver($driver, $merchant);
        if (! $gateway instanceof SupportsWebhook) {
            throw new EPayException("Driver [{$driver}] does not support webhooks.");
        }

        $result = $gateway->handleWebhook($request);
        $tx = $this->recorder->enabled() ? Transaction::reference($result->reference)->first() : null;
        if ($tx) {
            $this->manager->assertSameMerchant($tx, $merchant);
            $this->manager->assertSameMode($tx, $gateway);
        }
        $this->recorder->recordCallback($result->reference, $request->all());

        // An unsigned message is only a hint: ask the provider, using what was stored at checkout.
        $verified = $result->verified ? $result : $this->manager->ask($driver, 'verify', $result->reference, $merchant, fn () => $gateway->verify($result->reference, $tx?->money(), [
            'provider_reference' => $tx->provider_reference ?? $result->providerReference,
            'webhook' => $request->all(),
        ] + ($tx?->verifyContext() ?? [])));
        $this->recorder->recordResult($verified, $driver, 'webhook');

        // Some providers (NepalPay QR) expect a signed acknowledgement body built by the driver.
        $response = $result->meta['webhook_response'] ?? null;

        return [$verified->status->value, is_array($response) ? $response : ['ok' => true, 'status' => $verified->status->value]];
    }
}
