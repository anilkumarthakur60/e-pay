<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\LineItem;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\HmacSigner;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/**
 * Hamro Pay web checkout.
 *
 * ⚠ Unverified. Hamro Pay publishes no contract; this follows a community package (github.com/sarojsardar/HamroPay).
 * Its test hosts and the live API host answered in December 2026; the live checkout address is not known.
 *
 *   POST /v1/checkout/sessionId    → sessionId; the customer then posts a signed form to the checkout page
 *   POST /v1/checkout/transaction  → status (SUCCESS, FAILED, NOT_INITIATED, PENDING), amount
 *   Webhook: {merchantTxnId, status, amount} with a Signature header made with its own secret
 *
 * Signatures are base64(HMAC-SHA512) of the values joined by commas. Amounts are paisa.
 */
class HamroPayDriver extends AbstractDriver implements SupportsWebhook
{
    public function name(): Provider
    {
        return Provider::HamroPay;
    }

    public function requiredConfig(): array
    {
        return ['merchant_id', 'client_id', 'client_api_key', 'secret_key'];
    }

    protected function capabilities(): array
    {
        return $this->cfg('webhook_secret') ? [Capability::Webhook] : [];
    }

    /** Rs 10 to Rs 50,000. */
    public function amountLimits(): array
    {
        return [1000, 5000000];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'session' => 'https://uat-payclient.hamropatro.com/v1/checkout/sessionId', // ⚠ confirm with provider docs
                'status' => 'https://uat-payclient.hamropatro.com/v1/checkout/transaction', // ⚠ confirm with provider docs
                'gateway' => 'https://uat-checkout-pay.hamropatro.com/api/checkout', // ⚠ confirm with provider docs
            ],
            'live' => [
                'session' => 'https://payclient.hamropatro.com/v1/checkout/sessionId', // ⚠ confirm with provider docs
                'status' => 'https://payclient.hamropatro.com/v1/checkout/transaction', // ⚠ confirm with provider docs
                'gateway' => '',
            ],
        ];
    }

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $gateway = $this->endpoint('gateway');
        if ($gateway === '') {
            throw new ConfigurationException('Hamro Pay\'s live checkout address is not public. Ask Hamro Pay for it and set HAMROPAY_GATEWAY_URL.');
        }
        $amount = $request->totalAmount()->paisa;
        $merchant = (string) $this->cfg('merchant_id');

        $response = $this->client([$request->reference, $amount, $merchant])->post($this->endpoint('session'), [
            'merchantTxnId' => $request->reference,
            'transactionAmount' => $amount,
            'failedRedirectionUrl' => $this->withReference($this->failureUrl($request->failureUrl), $request->reference),
            'successRedirectionUrl' => $this->withReference($this->successUrl($request->successUrl), $request->reference),
            'productList' => array_map(fn (LineItem $item) => ['name' => $item->name, 'price' => $item->unitPrice->paisa, 'quantity' => $item->quantity], $request->items),
            'metadata' => (object) [],
            'merchantId' => $merchant,
        ]);
        $data = $this->json($response, 'sessionId');
        $session = $data['sessionId'] ?? null;
        if ($response->failed() || ! is_string($session) || $session === '') {
            $this->refuse('No checkout session', $data, $response->status());
        }
        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $amount]);

        return PaymentRedirect::post($gateway, [
            'merchant_id' => $merchant,
            'session_id' => $session,
            'token' => $this->sign([$merchant, $request->reference, $session, $amount]),
            'merchant_transaction_id' => $request->reference,
            'remarks' => $request->description,
        ], $request->reference);
    }

    public function referenceFromCallback(array $payload): ?string
    {
        $reference = $payload['merchantTxnId'] ?? $payload['merchant_transaction_id'] ?? $payload['reference'] ?? null;

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /** What the return carries is not documented, so it only says which payment to ask about. */
    public function handleCallback(array $payload): PaymentResult
    {
        return $this->result(PaymentStatus::Pending, (string) $this->referenceFromCallback($payload), raw: $payload);
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        $secret = (string) $this->cfg('webhook_secret');
        $signature = $request->header('Signature');
        $values = [$request->input('merchantTxnId'), (string) $this->cfg('merchant_id'), $request->input('status'), $request->input('amount')];

        return $secret !== '' && is_string($signature) && array_filter($values, is_scalar(...)) === $values
            && HmacSigner::sha512($secret)->verifyBase64(implode(',', $values), $signature);
    }

    public function handleWebhook(Request $request): PaymentResult
    {
        if (! $this->verifyWebhookSignature($request)) {
            throw InvalidSignatureException::for($this->driverKey());
        }

        return $this->handleCallback($request->all());
    }

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $merchant = (string) $this->cfg('merchant_id');
        $response = $this->client([$reference, $merchant])->post($this->endpoint('status'), ['merchantId' => $merchant, 'merchantTxnId' => $reference]);
        $data = $this->json($response, 'transaction');
        $native = $data['status'] ?? null;
        if ($response->failed() || ! is_string($native) || ($data['merchantTxnId'] ?? $reference) !== $reference) {
            $this->refuse('No status for this payment', $data, $response->status());
        }

        $status = match (strtoupper($native)) {
            'SUCCESS', 'COMPLETED' => PaymentStatus::Completed,
            'PENDING', 'NOT_INITIATED' => PaymentStatus::Pending,
            'FAILED' => PaymentStatus::Failed,
            default => PaymentStatus::Ambiguous,
        };
        $amount = $data['amount'] ?? null;
        $amount = is_numeric($amount) && (float) $amount === floor((float) $amount) ? Money::paisa((int) $amount) : null;
        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $amount, $reference);
        }

        return $this->result(
            $status,
            $reference,
            is_string($data['transactionId'] ?? null) ? $data['transactionId'] : null,
            $amount,
            $data,
            true,
            $status === PaymentStatus::Completed ? null : "Hamro Pay status: {$native}",
            null,
            $status === PaymentStatus::Completed ? now() : null,
        );
    }

    /** @param list<string|int> $values the start of the signed text; the client's own values follow */
    private function client(array $values): PendingRequest
    {
        return $this->http()->asJson()->withHeaders([
            'Client-Id' => (string) $this->cfg('client_id'),
            'Client-API-Key' => (string) $this->cfg('client_api_key'),
            'Signature' => $this->sign($values),
        ]);
    }

    /** @param list<string|int> $values */
    private function sign(array $values): string
    {
        return HmacSigner::sha512((string) $this->cfg('secret_key'))
            ->base64(implode(',', [...$values, (string) $this->cfg('client_id'), (string) $this->cfg('client_api_key')]));
    }

    private function withReference(string $url, string $reference): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query(['reference' => $reference]);
    }

    private function refuse(string $what, array $data, int $http): never
    {
        $this->fail($what.(is_string($data['message'] ?? null) ? ": {$data['message']}" : ''), is_scalar($data['code'] ?? null) ? (string) $data['code'] : null, $data, $http);
    }
}
