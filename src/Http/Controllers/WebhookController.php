<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\Enums\Capability;
use Anil\EPay\EPayManager;
use Anil\EPay\Events\CallbackRejected;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Jobs\ProcessWebhook;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Models\Webhook;
use Anil\EPay\Support\TransactionRecorder;
use Anil\EPay\Support\WebhookProcessor;
use ErrorException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\IpUtils;
use TypeError;

class WebhookController extends Controller
{
    public function __construct(
        protected EPayManager $manager,
        protected TransactionRecorder $recorder,
        protected WebhookProcessor $processor,
    ) {}

    public function __invoke(Request $request, string $driver, ?string $merchant = null): JsonResponse
    {
        try {
            $gateway = $this->manager->driver($driver, $merchant);
        } catch (ConfigurationException $e) {
            report($e);

            return response()->json(['message' => 'Unknown driver.'], 404);
        }

        if (! $gateway instanceof SupportsWebhook || ! $gateway->supports(Capability::Webhook)) {
            return response()->json(['message' => 'Webhooks not supported for this driver.'], 404);
        }

        if (! $this->isSigned($gateway, $request) && ! $this->isAllowedUnsigned($gateway, $request)) {
            CallbackRejected::report(InvalidSignatureException::for($driver), $driver, 'webhook', rescue(fn () => $gateway->referenceFromCallback($request->all()), report: false), $merchant, $request->ip());

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        try {
            if (! $this->recorder->enabled()) {
                return response()->json($this->processor->handle($driver, $request, $merchant)[1]);
            }

            $reference = $gateway->referenceFromCallback($request->all());
            $webhook = Webhook::receive($driver, $request, $reference, $merchant);
            if ($webhook->isHandled()) {
                return response()->json($webhook->response_payload);
            }

            $tx = $reference ? Transaction::reference($reference)->first() : null;
            if ($tx) {
                $this->manager->assertSameMerchant($tx, $merchant);
                $this->manager->assertSameMode($tx, $gateway);
            }

            $queue = config('epay.webhooks.queue');
            if ($queue && ! ($gateway instanceof AbstractDriver && $gateway->webhookNeedsReply())) {
                $response = ['ok' => true, 'status' => Webhook::QUEUED];
                $webhook->update(['status' => Webhook::QUEUED, 'response_payload' => $response]);
                ProcessWebhook::dispatch($webhook->id)->onQueue($queue);

                return response()->json($response);
            }

            return response()->json($this->processor->process($webhook, $request));
        } catch (EPayException $e) {
            CallbackRejected::report($e, $driver, 'webhook', rescue(fn () => $gateway->referenceFromCallback($request->all()), report: false), $merchant, $request->ip());
            report($e);

            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        } catch (ConnectionException $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => 'The provider could not be reached. Send this again later.'], 503);
        }
    }

    protected function isSigned(SupportsWebhook $gateway, Request $request): bool
    {
        try {
            return $gateway->verifyWebhookSignature($request);
        } catch (ErrorException|TypeError) {
            return false; // a list where the signed text belongs
        }
    }

    /** The allowlist covers drivers that cannot check a signature. It never excuses one that failed. */
    protected function isAllowedUnsigned(PaymentGateway $gateway, Request $request): bool
    {
        $list = config('epay.webhooks.ip_allowlist', []);

        return $list !== []
            && $gateway instanceof AbstractDriver
            && $gateway->acceptsUnsignedWebhook($request)
            && IpUtils::checkIp((string) $request->ip(), $list);
    }
}
