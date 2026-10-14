<?php

namespace Anil\EPay\Drivers\Card;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\HmacSigner;
use Illuminate\Support\Carbon;

/**
 * SmartChoice Technologies (SCT) card gateway — hosted payment page.
 *
 * ⚠ SCT publishes no e-commerce gateway API. Checked Oct 2026: https://docs.sct.com.np/ documents
 * only SMART PAY (IBFT), SMART QR and SMART SWITCH; https://sct.com.np/products/card-services/
 * lists "eCommerce" acquiring but no merchant documentation, and neither sandbox.sct.com.np nor
 * epay.sct.com.np resolves in DNS. The hosted-page URLs, field names and checksum recipe below
 * follow requirement.md §6.10 and MUST be replaced from the merchant kit SCT (Panipokhari,
 * Kathmandu; info@sct.com.np, +977-1-4546414) provides after onboarding through your acquiring bank.
 *
 * Endpoints  // ⚠ placeholders — override with config drivers.sct.endpoint_override
 *   Hosted page  sandbox https://sandbox.sct.com.np/epay/pay      live https://epay.sct.com.np/pay
 *   Status API   sandbox https://sandbox.sct.com.np/epay/status   live https://epay.sct.com.np/status
 *   Override any of them with config drivers.sct.endpoint_override = ['pay' => ..., 'status' => ...].
 *
 * Checksums are hex HMAC-SHA256 over the field VALUES joined by "|" in a fixed order
 * (see CHECKSUM_FIELDS)  // ⚠ confirm field order / separator with SCT merchant kit
 *
 * Spec: requirement.md §6.10
 */
class SctDriver extends AbstractDriver
{
    public const CHECKSUM_FIELDS = [
        'initiate' => ['merchant_id', 'order_id', 'amount', 'return_url'],
        'callback' => ['merchant_id', 'order_id', 'txn_id', 'status', 'amount'],
        'status_request' => ['merchant_id', 'order_id'],
        'status_response' => ['merchant_id', 'order_id', 'txn_id', 'status', 'amount'],
    ];

    private ?HmacSigner $signer = null;

    public function name(): Provider
    {
        return Provider::Sct;
    }

    public function requiredConfig(): array
    {
        return ['merchant_id', 'secret_key'];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'pay' => 'https://sandbox.sct.com.np/epay/pay', // ⚠ confirm with SCT merchant kit
                'status' => 'https://sandbox.sct.com.np/epay/status', // ⚠ confirm with SCT merchant kit
            ],
            'live' => [
                'pay' => 'https://epay.sct.com.np/pay', // ⚠ confirm with SCT merchant kit
                'status' => 'https://epay.sct.com.np/status', // ⚠ confirm with SCT merchant kit
            ],
        ];
    }

    protected function signer(): HmacSigner
    {
        return $this->signer ??= HmacSigner::sha256((string) $this->cfg('secret_key'));
    }

    /** hex(HMAC-SHA256("v1|v2|...")) over the values of $fields in CHECKSUM_FIELDS[$message] order. */
    public function checksum(array $fields, string $message): string
    {
        $fields += ['merchant_id' => (string) $this->cfg('merchant_id')];

        return $this->signer()->hex(HmacSigner::values($fields, self::CHECKSUM_FIELDS[$message], '|'));
    }

    protected function checksumValid(array $payload, string $message): bool
    {
        $given = (string) ($payload['checksum'] ?? '');
        if ($given === '') {
            return false;
        }

        return hash_equals(strtolower($this->checksum($payload, $message)), strtolower($given));
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $fields = [
            'merchant_id' => (string) $this->cfg('merchant_id'),
            'order_id' => $request->reference,
            'amount' => (string) $request->totalAmount()->paisa, // SCT takes paisa
            'currency' => $request->totalAmount()->currency,
            'description' => $request->description,
            'return_url' => $this->successUrl($request->successUrl),
            'cancel_url' => $this->failureUrl($request->failureUrl),
        ];
        $fields['checksum'] = $this->checksum($fields, 'initiate');

        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $fields['amount']]);

        return PaymentRedirect::post($this->endpoint('pay'), $fields, $request->reference);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload['order_id'] ?? null;

        return $ref !== null && $ref !== '' ? (string) $ref : null;
    }

    public function handleCallback(array $payload): PaymentResult
    {
        if (! $this->checksumValid($payload, 'callback')) {
            $this->log('warning', 'Callback checksum mismatch', ['reference' => $this->referenceFromCallback($payload)]);
            throw InvalidSignatureException::for($this->name()->value);
        }

        // Signed by SCT with the shared secret, but the status API remains the source of truth.
        return $this->fromPayload($payload, verified: false);
    }

    protected function fromPayload(array $payload, bool $verified): PaymentResult
    {
        $status = $this->mapStatus((string) ($payload['status'] ?? ''));
        $amount = isset($payload['amount']) && is_numeric($payload['amount']) ? Money::paisa((int) $payload['amount']) : null;

        return $this->result(
            $status,
            $this->referenceFromCallback($payload) ?? '',
            isset($payload['txn_id']) && $payload['txn_id'] !== '' ? (string) $payload['txn_id'] : null,
            $amount,
            $payload,
            $verified,
            $payload['message'] ?? null,
            null,
            $status === PaymentStatus::Completed ? ($this->parseTime($payload['txn_date'] ?? null) ?? Carbon::now()) : null,
            ['native_status' => $payload['status'] ?? null, 'card_type' => $payload['card_type'] ?? null],
        );
    }

    protected function mapStatus(string $status): PaymentStatus
    {
        return match (strtoupper($status)) {
            'SUCCESS' => PaymentStatus::Completed,
            'FAILED', 'FAILURE', 'FAIL' => PaymentStatus::Failed,
            'PENDING' => PaymentStatus::Pending,
            'CANCELLED', 'CANCELED', 'CANCEL' => PaymentStatus::Cancelled,
            'NOT_FOUND' => PaymentStatus::NotFound,
            default => PaymentStatus::Ambiguous,
        };
    }

    // ---------------------------------------------------------------- verify

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $body = [
            'merchant_id' => (string) $this->cfg('merchant_id'),
            'order_id' => $reference,
        ];
        $body['checksum'] = $this->checksum($body, 'status_request');

        $response = $this->http()->post($this->endpoint('status'), $body);
        $data = $this->json($response, 'status');

        if ($response->failed()) {
            $this->fail('status query failed: '.($data['message'] ?? 'HTTP '.$response->status()), $data['code'] ?? null, $data, $response->status());
        }
        if (! isset($data['status'])) {
            $this->fail('status response missing "status"', $data['code'] ?? null, $data, $response->status());
        }

        // The status response carries its own checksum; reject if it is present but wrong.
        if (isset($data['checksum']) && ! $this->checksumValid($data + ['order_id' => $reference], 'status_response')) {
            $this->log('warning', 'Status response checksum mismatch', ['reference' => $reference]);
            throw InvalidSignatureException::for($this->name()->value);
        }

        $result = $this->fromPayload($data + ['order_id' => $reference], verified: true);
        if ($result->status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $result->amount, $reference);
        }

        return $result;
    }

    protected function parseTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
