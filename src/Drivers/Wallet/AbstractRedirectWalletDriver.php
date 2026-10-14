<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\HmacSigner;
use Illuminate\Http\Client\PendingRequest;

/**
 * Shared shape for the smaller NRB-licensed wallets (CellPay, Namaste Pay, CG Pay, QPay,
 * MyPay, MOCO, Hamro Pay, PayWell, iPay).
 *
 *   initiate : POST {merchant_id, reference, amount, ..., signature} → JSON with a redirect URL
 *   return   : GET return_url?reference=&status=[&amount=&signature=]
 *   status   : POST {merchant_id, reference, signature} → JSON with status + paid amount
 *
 * Every provider-specific detail is an overridable hook:
 *   endpointMap()          sandbox / live URLs ('initiate', 'status')
 *   fields()               request / response field names
 *   signatureFields()      canonical-string field order for initiate
 *   statusSignatureFields() canonical-string field order for the status request
 *   callbackSignatureFields() fields signed on the return URL ([] = unsigned callback)
 *   canonical()            how the canonical string is built (default "v1|v2|v3")
 *   signer() / sign()      HMAC algorithm and encoding (default HMAC-SHA256 hex)
 *   statusMap()            native status → PaymentStatus
 *   amountValue()          how Money is serialised (default rupees with 2 decimals)
 *   headers()              extra HTTP headers
 *
 * Spec: requirement.md §6.5
 */
abstract class AbstractRedirectWalletDriver extends AbstractDriver
{
    public function requiredConfig(): array
    {
        return ['merchant_id', 'secret_key'];
    }

    // ---------------------------------------------------------------- hooks

    /**
     * Field names. Request keys are what we send; response keys are what we read.
     *
     * @return array<string,string>
     */
    protected function fields(): array
    {
        return [
            // initiate / status request
            'merchant_id' => 'merchant_id',
            'reference' => 'reference',
            'amount' => 'amount',
            'description' => 'description',
            'return_url' => 'return_url',
            'cancel_url' => 'cancel_url',
            'customer_name' => 'customer_name',
            'customer_phone' => 'customer_phone',
            'customer_email' => 'customer_email',
            'signature' => 'signature',
            // responses
            'redirect_url' => 'redirect_url',
            'status' => 'status',
            'provider_reference' => 'transaction_id',
            'paid_amount' => 'amount',
            'message' => 'message',
            'code' => 'code',
        ];
    }

    protected function field(string $key): string
    {
        return $this->fields()[$key] ?? $key;
    }

    /**
     * Field names on the (flat) return URL. Defaults to the request names for reference/signature
     * and plain `status`, `amount`, `transaction_id` for the rest.
     *
     * @return array<string,string>
     */
    protected function callbackFields(): array
    {
        return [
            'reference' => $this->field('reference'),
            'signature' => $this->field('signature'),
            'status' => 'status',
            'paid_amount' => 'amount',
            'provider_reference' => 'transaction_id',
        ];
    }

    protected function callbackField(string $key): string
    {
        return $this->callbackFields()[$key] ?? $key;
    }

    /** Logical field keys (see fields()) in the order they are signed at initiate. */
    protected function signatureFields(): array
    {
        return ['merchant_id', 'reference', 'amount'];
    }

    /** Logical field keys signed on the status request. */
    protected function statusSignatureFields(): array
    {
        return ['merchant_id', 'reference'];
    }

    /** Logical callback field keys (see callbackFields()) signed on the return URL; empty = unsigned. */
    protected function callbackSignatureFields(): array
    {
        return ['reference', 'paid_amount', 'status'];
    }

    /** Build the string that gets signed from already-named request data. */
    protected function canonical(array $data, array $names): string
    {
        return HmacSigner::values($data, $names, '|');
    }

    protected function signer(): HmacSigner
    {
        return HmacSigner::sha256((string) $this->cfg('secret_key'));
    }

    protected function sign(string $message): string
    {
        return $this->signer()->hex($message);
    }

    protected function signatureMatches(string $message, string $signature): bool
    {
        return $this->signer()->verifyHex($message, $signature);
    }

    /** @return array<string, PaymentStatus> keys uppercased */
    protected function statusMap(): array
    {
        return [
            'SUCCESS' => PaymentStatus::Completed,
            'SUCCESSFUL' => PaymentStatus::Completed,
            'COMPLETE' => PaymentStatus::Completed,
            'COMPLETED' => PaymentStatus::Completed,
            'PAID' => PaymentStatus::Completed,
            'PENDING' => PaymentStatus::Pending,
            'PROCESSING' => PaymentStatus::Pending,
            'INITIATED' => PaymentStatus::Initiated,
            'FAILED' => PaymentStatus::Failed,
            'FAIL' => PaymentStatus::Failed,
            'FAILURE' => PaymentStatus::Failed,
            'ERROR' => PaymentStatus::Failed,
            'DECLINED' => PaymentStatus::Failed,
            'CANCELLED' => PaymentStatus::Cancelled,
            'CANCELED' => PaymentStatus::Cancelled,
            'EXPIRED' => PaymentStatus::Expired,
            'TIMEOUT' => PaymentStatus::Expired,
            'REFUNDED' => PaymentStatus::Refunded,
            'NOT_FOUND' => PaymentStatus::NotFound,
            'NOTFOUND' => PaymentStatus::NotFound,
        ];
    }

    protected function mapStatus(mixed $native): PaymentStatus
    {
        $key = strtoupper(trim((string) $native));

        return $this->statusMap()[$key] ?? PaymentStatus::Ambiguous;
    }

    /** How a Money is serialised in requests (and how it is parsed back, see parseAmount()). */
    protected function amountValue(Money $money): string|int
    {
        return $money->toDecimalString();
    }

    protected function parseAmount(mixed $value): ?Money
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return Money::rupees((string) $value);
    }

    /** Extra headers for API calls (API keys etc). */
    protected function headers(): array
    {
        return [];
    }

    protected function client(): PendingRequest
    {
        $headers = $this->headers();

        return $headers ? $this->http()->withHeaders($headers) : $this->http();
    }

    /** True when the initiate / status JSON reports success at the envelope level. */
    protected function isOk(array $data, int $httpStatus): bool
    {
        if ($httpStatus >= 400) {
            return false;
        }
        $code = $data[$this->field('code')] ?? null;
        if ($code === null) {
            return true;
        }

        return in_array(strtolower((string) $code), ['0', '00', '000', '200', 'success', 'ok', 'true', '1'], true) || $code === true;
    }

    /** Where the redirect URL lives in the initiate response (supports dotted paths). */
    protected function redirectUrlFrom(array $data): ?string
    {
        $url = data_get($data, $this->field('redirect_url'));

        return is_string($url) && $url !== '' ? $url : null;
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $body = $this->initiateBody($request);
        $body[$this->field('signature')] = $this->sign($this->canonical($body, $this->named($this->signatureFields())));

        $response = $this->client()->post($this->endpoint('initiate'), $body);
        $data = $this->json($response, 'initiate');

        $url = $this->redirectUrlFrom($data);
        if (! $this->isOk($data, $response->status()) || $url === null) {
            $this->fail('initiate failed: '.($data[$this->field('message')] ?? 'no redirect URL in response'), $this->codeOf($data), $data, $response->status());
        }

        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $request->totalAmount()->toDecimalString()]);

        $providerRef = data_get($data, $this->field('provider_reference'));

        return PaymentRedirect::get($url, $request->reference, is_scalar($providerRef) ? (string) $providerRef : null);
    }

    /** The unsigned initiate body. Subclasses may extend it. */
    protected function initiateBody(PaymentRequest $request): array
    {
        $f = $this->fields();
        $body = [
            $f['merchant_id'] => (string) $this->cfg('merchant_id'),
            $f['reference'] => $request->reference,
            $f['amount'] => $this->amountValue($request->totalAmount()),
            $f['description'] => $request->description,
            $f['return_url'] => $this->successUrl($request->successUrl),
            $f['cancel_url'] => $this->failureUrl($request->failureUrl),
        ];
        if ($request->customer) {
            foreach (['customer_name' => 'name', 'customer_phone' => 'phone', 'customer_email' => 'email'] as $key => $prop) {
                if ($request->customer->{$prop} !== null) {
                    $body[$f[$key]] = $request->customer->{$prop};
                }
            }
        }

        return $body;
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload[$this->callbackField('reference')] ?? $payload['reference'] ?? null;

        return is_scalar($ref) && (string) $ref !== '' ? (string) $ref : null;
    }

    /**
     * GET return_url?reference=&status=&amount=&signature=
     * When the provider signs the return URL (callbackSignatureFields() non-empty) and a signature
     * is present, it is verified and InvalidSignatureException is thrown on mismatch.
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $reference = (string) ($this->referenceFromCallback($payload) ?? '');
        $sigField = $this->callbackField('signature');
        $signedNames = array_map(fn ($k) => $this->callbackField($k), $this->callbackSignatureFields());

        if ($signedNames !== [] && array_key_exists($sigField, $payload)) {
            if (! $this->signatureMatches($this->canonical($payload, $signedNames), (string) $payload[$sigField])) {
                $this->log('warning', 'Callback signature mismatch', ['reference' => $reference]);
                throw InvalidSignatureException::for($this->name()->value);
            }
        }

        $native = $payload[$this->callbackField('status')] ?? null;
        $status = $native === null ? PaymentStatus::Pending : $this->mapStatus($native);
        $providerRef = $payload[$this->callbackField('provider_reference')] ?? null;

        return $this->result(
            $status,
            $reference,
            is_scalar($providerRef) ? (string) $providerRef : null,
            $this->parseAmount($payload[$this->callbackField('paid_amount')] ?? null),
            $payload,
            false,
            $native !== null ? $this->name()->label().' status: '.$native : null,
        );
    }

    // ---------------------------------------------------------------- verify

    /** POST status {merchant_id, reference, signature}. */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $body = $this->statusBody($reference, $context);
        $body[$this->field('signature')] = $this->sign($this->canonical($body, $this->named($this->statusSignatureFields())));

        $response = $this->client()->post($this->endpoint('status'), $body);
        $data = $this->json($response, 'status');

        $native = data_get($data, $this->field('status'));
        if ($native === null) {
            if ($response->status() === 404) {
                return $this->result(PaymentStatus::NotFound, $reference, null, null, $data, true, $data[$this->field('message')] ?? null);
            }
            $this->fail('status check failed: '.($data[$this->field('message')] ?? 'no status in response'), $this->codeOf($data), $data, $response->status());
        }

        $status = $this->mapStatus($native);
        $actual = $this->parseAmount(data_get($data, $this->field('paid_amount')));

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        $providerRef = data_get($data, $this->field('provider_reference'));

        return $this->result(
            $status,
            $reference,
            is_scalar($providerRef) ? (string) $providerRef : ($context['provider_reference'] ?? null),
            $actual,
            $data,
            true,
            $status === PaymentStatus::Completed ? null : $this->name()->label().' status: '.$native,
            null,
            $status === PaymentStatus::Completed ? now() : null,
        );
    }

    protected function statusBody(string $reference, array $context): array
    {
        $f = $this->fields();

        return [
            $f['merchant_id'] => (string) $this->cfg('merchant_id'),
            $f['reference'] => $reference,
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** Translate logical field keys to provider field names. */
    protected function named(array $logicalKeys): array
    {
        return array_map(fn ($k) => $this->field($k), $logicalKeys);
    }

    protected function codeOf(array $data): ?string
    {
        $code = $data[$this->field('code')] ?? null;

        return is_scalar($code) ? (string) $code : null;
    }
}
