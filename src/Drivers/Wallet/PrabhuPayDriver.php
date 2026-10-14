<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\LineItem;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;

/**
 * Prabhu Pay ePayment.
 *
 * Research status (2026-10): Prabhu Pay publishes NO developer documentation. The hosts used below
 * (stageapi.prabhupay.com, api.prabhupay.com) and the community-cited testsys.prabhupay.com all fail DNS,
 * so nothing in this driver could be probed. The only public integration found is a community WooCommerce
 * plugin that talks to a different, OTP-based API: `api/Epayment/GetOtp` (sends an OTP to the customer's
 * wallet) followed by `ConfirmPayment` (OTP + amount), with "00" as the success status — i.e. an on-site
 * flow, not the redirect flow modelled here. Treat every endpoint, field and status below as ⚠ unverified
 * and reconcile against the merchant kit before going live (use endpoint_override for the URLs).
 *
 * Endpoints (⚠ confirm with provider docs)
 *   staging : https://stageapi.prabhupay.com/api/EPayment/{Initiate|CheckStatus}
 *   live    : https://api.prabhupay.com/api/EPayment/{Initiate|CheckStatus}
 *
 * Flow (⚠)
 *   Initiate   POST {merchantId, password, totalAmount, invoiceNo, productDetails[], returnUrl, cancelUrl}
 *              → {status, message, data:{redirectionUrl}}
 *   Callback   GET returnUrl?invoiceNo=&status=   (unsigned, hint only)
 *   Verify     POST CheckStatus {merchantId, password, invoiceNo} → {status, data:{transactionId, amount, status}}
 *
 * Mapping: 00 / Success → COMPLETED, Pending → PENDING, Failed → FAILED, Cancelled → CANCELLED. Amounts in rupees.
 * The "00" success code is the one value corroborated by the community plugin.
 *
 * Spec: requirement.md §6.4
 */
class PrabhuPayDriver extends AbstractDriver
{
    public function name(): Provider
    {
        return Provider::PrabhuPay;
    }

    public function requiredConfig(): array
    {
        return ['merchant_id', 'password'];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://stageapi.prabhupay.com/api/EPayment/Initiate', // ⚠ confirm with provider docs
                'status' => 'https://stageapi.prabhupay.com/api/EPayment/CheckStatus', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.prabhupay.com/api/EPayment/Initiate', // ⚠ confirm with provider docs
                'status' => 'https://api.prabhupay.com/api/EPayment/CheckStatus', // ⚠ confirm with provider docs
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $items = $request->items !== []
            ? array_map(fn (LineItem $i) => [
                'name' => $i->name,
                'quantity' => $i->quantity,
                'price' => $i->unitPrice->toDecimalString(),
                'amount' => $i->total()->toDecimalString(),
            ], $request->items)
            : [['name' => $request->description, 'quantity' => 1, 'price' => $request->totalAmount()->toDecimalString(), 'amount' => $request->totalAmount()->toDecimalString()]];

        $response = $this->http()->post($this->endpoint('initiate'), [
            'merchantId' => (string) $this->cfg('merchant_id'),
            'password' => (string) $this->cfg('password'),
            'totalAmount' => $request->totalAmount()->toDecimalString(),
            'invoiceNo' => $request->reference,
            'productDetails' => $items,
            'returnUrl' => $this->successUrl($request->successUrl),
            'cancelUrl' => $this->failureUrl($request->failureUrl),
        ]);
        $data = $this->json($response, 'Initiate');

        $url = $data['data']['redirectionUrl'] ?? null;
        if ($response->failed() || ! $this->isOk($data['status'] ?? null) || ! is_string($url) || $url === '') {
            $this->fail('Initiate failed: '.($data['message'] ?? 'unknown error'), isset($data['status']) ? (string) $data['status'] : null, $data, $response->status());
        }

        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $request->totalAmount()->toDecimalString()]);

        return PaymentRedirect::get($url, $request->reference, isset($data['data']['transactionId']) ? (string) $data['data']['transactionId'] : null);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        return isset($payload['invoiceNo']) ? (string) $payload['invoiceNo'] : null;
    }

    /** GET returnUrl?invoiceNo=&status= — unsigned hint. */
    public function handleCallback(array $payload): PaymentResult
    {
        $status = isset($payload['status']) ? $this->mapStatus($payload['status']) : PaymentStatus::Pending;

        return $this->result(
            $status,
            (string) ($payload['invoiceNo'] ?? ''),
            isset($payload['transactionId']) ? (string) $payload['transactionId'] : null,
            isset($payload['amount']) && is_numeric($payload['amount']) ? Money::rupees((string) $payload['amount']) : null,
            $payload,
            false,
            isset($payload['status']) ? 'Prabhu Pay status: '.$payload['status'] : null,
        );
    }

    // ---------------------------------------------------------------- verify

    /** POST CheckStatus {merchantId, password, invoiceNo}. */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $response = $this->http()->post($this->endpoint('status'), [
            'merchantId' => (string) $this->cfg('merchant_id'),
            'password' => (string) $this->cfg('password'),
            'invoiceNo' => $reference,
        ]);
        $data = $this->json($response, 'CheckStatus');

        if ($response->failed() && ! isset($data['status'])) {
            $this->fail('CheckStatus failed', (string) $response->status(), $data, $response->status());
        }

        $inner = is_array($data['data'] ?? null) ? $data['data'] : [];

        if (! $this->isOk($data['status'] ?? null)) {
            $message = strtolower((string) ($data['message'] ?? ''));
            if (str_contains($message, 'not found') || str_contains($message, 'no record') || str_contains($message, 'invalid invoice')) {
                return $this->result(PaymentStatus::NotFound, $reference, null, null, $data, true, $data['message'] ?? null);
            }
            $this->fail('CheckStatus error: '.($data['message'] ?? 'unknown error'), isset($data['status']) ? (string) $data['status'] : null, $data, $response->status());
        }

        $status = $this->mapStatus($inner['status'] ?? $data['status'] ?? null);
        $actual = isset($inner['amount']) && is_numeric($inner['amount']) ? Money::rupees((string) $inner['amount']) : null;

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            $status,
            $reference,
            isset($inner['transactionId']) ? (string) $inner['transactionId'] : null,
            $actual,
            $data,
            true,
            $status === PaymentStatus::Completed ? null : ('Prabhu Pay status: '.($inner['status'] ?? $data['message'] ?? 'unknown')),
            null,
            $status === PaymentStatus::Completed ? now() : null,
        );
    }

    // ---------------------------------------------------------------- helpers

    protected function isOk(mixed $status): bool
    {
        return in_array(strtolower((string) $status), ['00', 'success', 'ok'], true);
    }

    protected function mapStatus(mixed $native): PaymentStatus
    {
        return match (strtolower(trim((string) $native))) {
            '00', 'success', 'succeeded', 'completed', 'complete' => PaymentStatus::Completed,
            'pending', 'processing', 'initiated' => PaymentStatus::Pending,
            'failed', 'fail', 'failure', 'error' => PaymentStatus::Failed,
            'cancelled', 'canceled', 'cancel' => PaymentStatus::Cancelled,
            'expired' => PaymentStatus::Expired,
            'refunded' => PaymentStatus::Refunded,
            'not found', 'not_found' => PaymentStatus::NotFound,
            default => PaymentStatus::Ambiguous,
        };
    }
}
