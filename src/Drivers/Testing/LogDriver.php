<?php

namespace Anil\EPay\Drivers\Testing;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;

/** Logs the request and bounces straight to the success URL. For local UI work only. */
class LogDriver extends AbstractDriver
{
    public function name(): Provider
    {
        return Provider::Log;
    }

    protected function endpointMap(): array
    {
        return ['sandbox' => [], 'live' => []];
    }

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $this->log('info', 'initiate', $request->toArray());
        $url = $this->successUrl($request->successUrl);
        $sep = str_contains($url, '?') ? '&' : '?';

        return PaymentRedirect::get($url.$sep.http_build_query(['reference' => $request->reference, 'status' => 'log']), $request->reference);
    }

    public function referenceFromCallback(array $payload): ?string
    {
        return $payload['reference'] ?? null;
    }

    public function handleCallback(array $payload): PaymentResult
    {
        $this->log('info', 'callback', $payload);

        return $this->result(PaymentStatus::Completed, $payload['reference'] ?? '', null, null, $payload);
    }

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $this->log('info', 'verify', ['reference' => $reference]);

        return $this->result(PaymentStatus::Completed, $reference, 'LOG-'.$reference, $expectedAmount, [], true);
    }
}
