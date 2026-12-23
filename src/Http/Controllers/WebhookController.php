<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Jobs\ProcessWebhook;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\Redactor;
use Anil\EPay\Support\TransactionRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

class WebhookController extends Controller
{
    public function __construct(
        protected EPayManager $manager,
        protected TransactionRecorder $recorder,
    ) {}

    public function __invoke(Request $request, string $driver): JsonResponse
    {
        $gateway = $this->manager->driver($driver);

        if (! $gateway instanceof SupportsWebhook) {
            return response()->json(['message' => 'Webhooks not supported for this driver.'], 404);
        }

        if (! $gateway->verifyWebhookSignature($request)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $reference = $gateway->referenceFromCallback($request->all());
        $tx = $reference && $this->recorder->enabled() ? Transaction::reference($reference)->first() : null;
        if ($tx) {
            try {
                $this->manager->assertSameMode($tx, $gateway);
            } catch (EPayException $e) {
                report($e);

                return response()->json(['ok' => false, 'message' => 'Payment mode mismatch.'], 422);
            }
        }

        $dedupKey = hash('sha256', $driver.'|'.$request->getContent());
        $existing = DB::table('epay_webhooks')->where('dedup_key', $dedupKey)->first();
        if ($existing) {
            $payload = $existing->response_payload ? json_decode($existing->response_payload, true) : ['ok' => true, 'status' => $existing->status];

            return response()->json($payload);
        }

        if ($queue = config('epay.webhooks.queue')) {
            ProcessWebhook::dispatch($driver, $request->all())
                ->onQueue($queue);

            $response = ['ok' => true, 'status' => 'queued'];
            $this->storeWebhook($dedupKey, $driver, new PaymentResult(
                PaymentStatus::Ambiguous,
                $gateway->name(),
                (string) ($gateway->referenceFromCallback($request->all()) ?? ''),
            ), $request, $response);

            return response()->json($response);
        }

        try {
            $result = $gateway->handleWebhook($request);
            // Webhook payloads are trusted only when signed; drivers mark verified accordingly.
            $verified = $result->verified ? $result : $gateway->verify($result->reference, null, ['provider_reference' => $result->providerReference, 'webhook' => $request->all()]);
            $this->recorder->recordCallback($result->reference, $request->all());
            $this->recorder->recordResult($verified, $driver, 'webhook');

            // Some providers (NepalPay QR) expect a signed acknowledgement body built by the driver.
            if (isset($result->meta['webhook_response']) && is_array($result->meta['webhook_response'])) {
                $response = $result->meta['webhook_response'];
                $this->storeWebhook($dedupKey, $driver, $result, $request, $response);

                return response()->json($response);
            }

            $response = ['ok' => true, 'status' => $verified->status->value];
            $this->storeWebhook($dedupKey, $driver, $verified, $request, $response);

            return response()->json($response);
        } catch (EPayException $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    protected function storeWebhook(string $dedupKey, string $driver, $result, Request $request, array $response): void
    {
        DB::table('epay_webhooks')->insert([
            'id' => (string) Str::ulid(),
            'dedup_key' => $dedupKey,
            'driver' => $driver,
            'reference' => $result->reference,
            'raw_body' => $request->getContent(),
            'headers' => json_encode(Redactor::redact($this->safeWebhookHeaders($request))),
            'status' => $result->status->value,
            'response_payload' => json_encode($response),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function safeWebhookHeaders(Request $request): array
    {
        $allowed = ['content-type', 'x-request-id', 'x-provider', 'x-provider-event'];
        $safe = [];
        foreach ($allowed as $header) {
            if ($request->headers->has($header)) {
                $safe[$header] = $request->headers->get($header);
            }
        }

        return $safe;
    }

    protected function ipAllowed(?string $ip): bool
    {
        $list = config('epay.webhooks.ip_allowlist', []);
        if (! $ip || $list === []) {
            return false;
        }

        return IpUtils::checkIp($ip, $list);
    }
}
