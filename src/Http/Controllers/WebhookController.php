<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Support\TransactionRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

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
            if (! $this->ipAllowed($request->ip())) {
                return response()->json(['message' => 'Invalid signature.'], 401);
            }
        }

        try {
            $result = $gateway->handleWebhook($request);
            // Webhook payloads are trusted only when signed; drivers mark verified accordingly.
            $verified = $result->verified ? $result : $gateway->verify($result->reference, null, ['provider_reference' => $result->providerReference, 'webhook' => $request->all()]);
            $this->recorder->recordCallback($result->reference, $request->all());
            $this->recorder->recordResult($verified, $driver);

            // Some providers (NepalPay QR) expect a signed acknowledgement body built by the driver.
            if (isset($result->meta['webhook_response']) && is_array($result->meta['webhook_response'])) {
                return response()->json($result->meta['webhook_response']);
            }

            return response()->json(['ok' => true, 'status' => $verified->status->value]);
        } catch (EPayException $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    protected function ipAllowed(?string $ip): bool
    {
        $list = config('epay.webhooks.ip_allowlist', []);
        if (! $ip || $list === []) {
            return false;
        }
        foreach ($list as $cidr) {
            $cidr = trim($cidr);
            if ($cidr === '') {
                continue;
            }
            if (! str_contains($cidr, '/')) {
                if ($ip === $cidr) {
                    return true;
                }

                continue;
            }
            [$subnet, $bits] = explode('/', $cidr, 2);
            $ipL = ip2long($ip);
            $subL = ip2long($subnet);
            if ($ipL === false || $subL === false) {
                continue;
            }
            $mask = -1 << (32 - (int) $bits);
            if (($ipL & $mask) === ($subL & $mask)) {
                return true;
            }
        }

        return false;
    }
}
