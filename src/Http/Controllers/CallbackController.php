<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\TransactionRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * Generic return handler: parse callback → verify server-side → persist → event → redirect.
 */
class CallbackController extends Controller
{
    public function __construct(
        protected EPayManager $manager,
        protected TransactionRecorder $recorder,
    ) {}

    public function success(Request $request, string $driver): RedirectResponse
    {
        return $this->handle($request, $driver, false);
    }

    public function cancel(Request $request, string $driver): RedirectResponse
    {
        return $this->handle($request, $driver, true);
    }

    protected function handle(Request $request, string $driverName, bool $cancelled): RedirectResponse
    {
        $payload = array_merge($request->query(), $request->post());
        $gateway = $this->manager->driver($driverName);
        $reference = $gateway->referenceFromCallback($payload) ?? $request->query('reference') ?? $request->query('ref');

        if ($cancelled) {
            $result = new PaymentResult(PaymentStatus::Cancelled, $gateway->name(), (string) $reference, raw: $payload, verified: true, message: 'User cancelled');
            if ($reference) {
                $this->recorder->recordCallback($reference, $payload);
                $tx = $this->recorder->recordResult($result, $driverName);
            }

            return $this->redirect(false, $reference, 'cancelled', $tx ?? null);
        }

        $tx = null;
        try {
            $provisional = $gateway->handleCallback($payload);
            $reference = $provisional->reference ?: $reference;
            $tx = $this->recorder->recordCallback($reference, $payload);

            if ($provisional->status === PaymentStatus::Cancelled) {
                $result = $provisional->withVerified();
            } else {
                $expected = $tx?->money();
                $result = $gateway->verify($reference, $expected, [
                    'provider_reference' => $provisional->providerReference ?? $tx?->provider_reference,
                    'callback' => $payload,
                ]);
            }
            $tx = $this->recorder->recordResult($result, $driverName);

            return $this->redirect($result->isSuccessful(), $reference, $result->status->value, $tx);
        } catch (InvalidSignatureException|AmountMismatchException $e) {
            Log::warning('[epay] callback rejected: '.$e->getMessage(), ['driver' => $driverName, 'reference' => $reference]);
            if ($reference) {
                $this->recorder->recordResult(new PaymentResult(PaymentStatus::Failed, $gateway->name(), $reference, raw: [], verified: true, message: $e->getMessage()), $driverName);
            }

            return $this->redirect(false, $reference, 'failed', $tx);
        } catch (EPayException $e) {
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
