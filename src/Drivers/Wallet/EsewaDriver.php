<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\HmacSigner;

/**
 * eSewa ePay v2.
 *
 * Official docs (verified 2026-10):
 *   https://developer.esewa.com.np/pages/Epay              (current page: form, signature, status check, FAQ)
 *   https://developer.esewa.com.np/pages/Test-credentials  (sandbox credentials)
 *   https://developer.esewa.com.np/pages/Epay-V2           (older copy of the same spec)
 *
 * Endpoints
 *   sandbox form   : https://rc-epay.esewa.com.np/api/epay/main/v2/form
 *   sandbox status : https://rc.esewa.com.np/api/epay/transaction/status/
 *   live form      : https://epay.esewa.com.np/api/epay/main/v2/form
 *   live status    : https://epay.esewa.com.np/api/epay/transaction/status/
 *
 * The two official pages disagree on the status host: /pages/Epay prints rc.esewa.com.np (test) and
 * esewa.com.np (live); /pages/Epay-V2 prints uat.esewa.com.np (test) and epay.esewa.com.np (live).
 * Probed 2026-10: rc.esewa.com.np, epay.esewa.com.np and esewa.com.np all answer the status query;
 * uat.esewa.com.np does not resolve. Use endpoint_override if eSewa moves the API again.
 *
 * Flow: auto-submitted form POST → user pays → eSewa redirects to success_url?data=<base64 JSON>
 * (signed with HMAC-SHA256) → verify() calls the status API (the only source of truth).
 * failure_url is hit after a FAILURE *or PENDING* transaction and carries no payload.
 *
 * Amounts are sent/received in rupees (compact decimal strings, e.g. "100" or "100.5").
 * transaction_uuid must be unique and may contain only letters, digits and hyphens (official rule).
 * The customer must finish paying within 5 minutes of logging in on the eSewa page.
 *
 * Spec: requirement.md §6.1
 */
class EsewaDriver extends AbstractDriver
{
    public const SIGNED_FIELDS = ['total_amount', 'transaction_uuid', 'product_code'];

    public function name(): Provider
    {
        return Provider::Esewa;
    }

    public function requiredConfig(): array
    {
        return ['product_code', 'secret_key'];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'form' => 'https://rc-epay.esewa.com.np/api/epay/main/v2/form',
                'status' => 'https://rc.esewa.com.np/api/epay/transaction/status/',
            ],
            'live' => [
                'form' => 'https://epay.esewa.com.np/api/epay/main/v2/form',
                'status' => 'https://epay.esewa.com.np/api/epay/transaction/status/',
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        if (! preg_match('/^[A-Za-z0-9-]+$/', $request->reference)) {
            throw new GatewayException(sprintf('%s: transaction_uuid [%s] may only contain letters, digits and hyphens.', $this->name()->label(), $request->reference), 'invalid_reference');
        }

        $fields = [
            'amount' => $request->amount->toCompactString(),
            'tax_amount' => ($request->taxAmount ?? Money::zero())->toCompactString(),
            'total_amount' => $request->totalAmount()->toCompactString(),
            'transaction_uuid' => $request->reference,
            'product_code' => (string) $this->cfg('product_code'),
            'product_service_charge' => ($request->serviceCharge ?? Money::zero())->toCompactString(),
            'product_delivery_charge' => ($request->deliveryCharge ?? Money::zero())->toCompactString(),
            'success_url' => $this->successUrl($request->successUrl),
            'failure_url' => $this->failureUrl($request->failureUrl),
            'signed_field_names' => implode(',', self::SIGNED_FIELDS),
        ];
        $fields['signature'] = $this->sign($fields, self::SIGNED_FIELDS);

        $this->log('info', 'initiate', ['reference' => $request->reference, 'total_amount' => $fields['total_amount']]);

        return PaymentRedirect::post($this->endpoint('form'), $fields, $request->reference);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $data = $this->decodeCallback($payload);

        return $data['transaction_uuid'] ?? $payload['transaction_uuid'] ?? null;
    }

    /**
     * success_url receives ?data=<base64 JSON>. failure_url receives nothing → CANCELLED (unverified; eSewa
     * also sends the customer there after a PENDING transaction, so the caller must still run verify()).
     *
     * @throws InvalidSignatureException when the HMAC over signed_field_names does not match
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $data = $this->decodeCallback($payload);

        if ($data === null) {
            // failure_url carries no payload; the user backed out of the eSewa page.
            return $this->result(PaymentStatus::Cancelled, (string) ($payload['transaction_uuid'] ?? ''), null, null, $payload, false, 'No callback payload (user cancelled)');
        }

        $signedFields = array_filter(array_map('trim', explode(',', (string) ($data['signed_field_names'] ?? ''))));
        $signature = (string) ($data['signature'] ?? '');

        if ($signedFields === [] || $signature === '' || ! $this->signer()->verifyBase64(HmacSigner::canonical($data, $signedFields), $signature)) {
            $this->log('warning', 'Callback signature mismatch', ['reference' => $data['transaction_uuid'] ?? null]);
            throw InvalidSignatureException::for($this->name()->value);
        }

        $status = $this->mapStatus($data['status'] ?? null);

        return $this->result(
            $status,
            (string) ($data['transaction_uuid'] ?? ''),
            $data['transaction_code'] ?? null,
            isset($data['total_amount']) ? $this->rupees($data['total_amount']) : null,
            $data,
            false,
            null,
        );
    }

    // ---------------------------------------------------------------- verify

    /**
     * GET status?product_code=&total_amount=&transaction_uuid=
     *
     * The status API needs the total amount as a query parameter. It is resolved from, in order:
     *   1. $expectedAmount
     *   2. $context['callback']['data'] (the raw base64 callback) → total_amount
     *   3. $context['callback']['total_amount'] (rupees)
     *   4. $context['amount'] (paisa)
     *   5. $context['provider_amount'] (rupees, as eSewa formats it)
     * If none is available a GatewayException is thrown: eSewa cannot look up a transaction by uuid alone.
     */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $total = $expectedAmount ?? $this->amountFromContext($context)
            ?? $this->fail('verify() requires the total amount (pass $expectedAmount or context[amount|provider_amount|callback]).', 'missing_amount');

        $response = $this->http()->get($this->endpoint('status'), [
            'product_code' => (string) $this->cfg('product_code'),
            'total_amount' => $total->toCompactString(),
            'transaction_uuid' => $reference,
        ]);
        $data = $this->json($response, 'status check');

        if (! isset($data['status'])) {
            // Documented error envelope: {"code": 0, "error_message": "Service is currently unavailable"}
            $message = $data['error_message'] ?? $data['message'] ?? 'status check failed';
            $this->fail((string) $message, isset($data['code']) ? (string) $data['code'] : (string) $response->status(), $data, $response->status());
        }

        $status = $this->mapStatus($data['status']);
        $actual = isset($data['total_amount']) ? $this->rupees($data['total_amount']) : null;

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            $status,
            (string) ($data['transaction_uuid'] ?? $reference),
            $data['ref_id'] ?? $data['refId'] ?? null, // older doc page spells it refId
            $actual,
            $data,
            true,
            $status === PaymentStatus::Completed ? null : ('eSewa status: '.$data['status']),
            null,
            $status === PaymentStatus::Completed ? now() : null,
        );
    }

    // ---------------------------------------------------------------- helpers

    protected function signer(): HmacSigner
    {
        return HmacSigner::sha256((string) $this->cfg('secret_key'));
    }

    /** base64( HMAC-SHA256( "k1=v1,k2=v2,...", secret ) ) */
    protected function sign(array $data, array $fields): string
    {
        return $this->signer()->base64(HmacSigner::canonical($data, $fields));
    }

    /** Decode `data` (base64 JSON) from the success callback. Null when absent or undecodable. */
    protected function decodeCallback(array $payload): ?array
    {
        $raw = $payload['data'] ?? null;
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $json = base64_decode(strtr($raw, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    protected function mapStatus(?string $native): PaymentStatus
    {
        return match (strtoupper((string) $native)) {
            'COMPLETE', 'COMPLETED' => PaymentStatus::Completed,
            'PENDING' => PaymentStatus::Pending,
            'FULL_REFUND' => PaymentStatus::Refunded,
            'PARTIAL_REFUND' => PaymentStatus::PartiallyRefunded,
            'AMBIGUOUS' => PaymentStatus::Ambiguous,
            'NOT_FOUND' => PaymentStatus::NotFound,
            'CANCELED', 'CANCELLED' => PaymentStatus::Cancelled,
            default => PaymentStatus::Ambiguous,
        };
    }

    /** eSewa returns "100.0" for 100; rounding to paisa gives a 2-decimal tolerant comparison. */
    protected function rupees(mixed $value): ?Money
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return Money::rupees((string) $value);
    }

    protected function amountFromContext(array $context): ?Money
    {
        $cb = $context['callback'] ?? [];
        if (is_array($cb)) {
            $decoded = $this->decodeCallback($cb);
            if (isset($decoded['total_amount'])) {
                return $this->rupees($decoded['total_amount']);
            }
            if (isset($cb['total_amount'])) {
                return $this->rupees($cb['total_amount']);
            }
        }
        if (isset($context['amount']) && is_numeric($context['amount'])) {
            return Money::paisa((int) $context['amount']);
        }
        if (isset($context['provider_amount'])) {
            return $this->rupees($context['provider_amount']);
        }

        return null;
    }
}
