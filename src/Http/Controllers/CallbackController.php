<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Events\CallbackRejected;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\TransactionRecorder;
use ErrorException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use TypeError;

/**
 * Generic return handler: parse callback → verify server-side → persist → event → redirect.
 */
class CallbackController extends Controller
{
    public function __construct(
        protected EPayManager $manager,
        protected TransactionRecorder $recorder,
    ) {}

    public function success(Request $request, string $driver, ?string $merchant = null): RedirectResponse
    {
        return $this->handle($request, $driver, $merchant, false);
    }

    public function cancel(Request $request, string $driver, ?string $merchant = null): RedirectResponse
    {
        return $this->handle($request, $driver, $merchant, true);
    }

    protected function handle(Request $request, string $driverName, ?string $merchant, bool $cancelled): RedirectResponse
    {
        $payload = array_merge($request->query(), $request->post());
        try {
            $gateway = $this->manager->driver($driverName, $merchant);
        } catch (ConfigurationException $e) {
            report($e);
            throw new NotFoundHttpException(previous: $e);
        }
        $reference = $tx = null;

        try {
            try {
                $named = $request->query('reference') ?? $request->query('ref');
                $reference = $gateway->referenceFromCallback($payload) ?? (is_string($named) ? $named : null);
                $provisional = $cancelled ? null : $gateway->handleCallback($payload);
            } catch (ErrorException|TypeError $e) {
                // A list where text belongs. No provider sends that, so it is not worth an error report.
                Log::warning('[epay] malformed callback: '.$e->getMessage(), ['driver' => $driverName]);

                return $this->redirect(false, null, 'rejected', null);
            }
            $reference = $provisional?->reference ?: $reference;
            $tx = $reference && $this->recorder->enabled() ? Transaction::reference($reference)->first() : null;
            if ($tx) {
                $this->manager->assertSameMerchant($tx, $merchant);
                $this->manager->assertSameMode($tx, $gateway);
                $tx = $this->recorder->recordCallback($reference, $payload, $provisional->meta['verify_with'] ?? []);
            }

            if (! $reference || (! $tx && ($cancelled || $this->recorder->enabled()))) {
                Log::warning('[epay] callback for unknown reference', ['driver' => $driverName, 'reference' => $reference]);

                return $this->redirect(false, $reference, 'unknown', null);
            }

            if ($provisional?->status === PaymentStatus::Cancelled && $provisional->verified) {
                $result = $provisional;
            } else {
                // The stored provider reference wins: a callback could name someone else's paid transaction.
                $result = $this->manager->ask($driverName, 'verify', $reference, $merchant, fn () => $gateway->verify($reference, $tx?->money(), [
                    'provider_reference' => $tx->provider_reference ?? $provisional?->providerReference,
                    'callback' => $payload,
                ] + ($tx?->verifyContext() ?? [])));
            }
            $result = $this->recorder->normalize($result);
            $tx = $this->recorder->recordResult($result, $driverName, 'callback');

            return $this->redirect($result->isSuccessful(), $reference, $result->status->value, $tx);
        } catch (InvalidSignatureException|AmountMismatchException $e) {
            CallbackRejected::report($e, $driverName, 'callback', $reference, $merchant, $request->ip());
            Log::warning('[epay] callback rejected: '.$e->getMessage(), ['driver' => $driverName, 'reference' => $reference]);

            return $this->redirect(false, $reference, 'rejected', $tx);
        } catch (GatewayException|ConnectionException $e) {
            // The provider could not answer, so the outcome is unknown: keep the payment open and check again later.
            report($e);
            $tx ??= $reference && $this->recorder->enabled() ? Transaction::reference($reference)->first() : null;
            if ($tx && $tx->driver === $driverName) {
                $this->recorder->queueRecheck($tx);
            }

            return $this->redirect(false, $reference, 'pending', $tx);
        } catch (EPayException $e) {
            CallbackRejected::report($e, $driverName, 'callback', $reference, $merchant, $request->ip());
            report($e);

            return $this->redirect(false, $reference, 'error', $tx);
        }
    }

    protected function redirect(bool $success, ?string $reference, string $status, ?Transaction $tx): RedirectResponse
    {
        $url = $success ? config('epay.urls.success') : config('epay.urls.failure');
        $url = $url ?: ($success ? config('epay.urls.failure') : null) ?: url('/');
        $sep = str_contains($url, '?') ? '&' : '?';

        return redirect()->to($url.$sep.http_build_query(array_filter([
            'reference' => $reference,
            'status' => $status,
            'tx' => $tx?->id,
        ])));
    }
}
