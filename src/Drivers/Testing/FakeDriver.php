<?php

namespace Anil\EPay\Drivers\Testing;

use Anil\EPay\Contracts\SupportsRefund;
use Anil\EPay\Contracts\SupportsVoid;
use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\DTO\RefundResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * In-memory driver for application tests and local development.
 *
 * initiate() redirects to /epay/fake/{reference}, a page with Approve / Decline / Cancel buttons.
 * The chosen outcome is stored in cache and returned by verify().
 */
class FakeDriver extends AbstractDriver implements SupportsRefund, SupportsVoid, SupportsWebhook
{
    public const CACHE_PREFIX = 'epay:fake:';

    /** @var array<string, PaymentRequest> */
    public static array $initiated = [];

    /** @var array<string, PaymentStatus> */
    public static array $outcomes = [];

    public static ?string $nextRefundFailure = null;

    public function name(): Provider
    {
        return Provider::Fake;
    }

    protected function endpointMap(): array
    {
        return ['sandbox' => [], 'live' => []];
    }

    protected function capabilities(): array
    {
        return [Capability::Refund, Capability::PartialRefund, Capability::Void, Capability::Webhook];
    }

    public static function reset(): void
    {
        static::$initiated = [];
        static::$outcomes = [];
        static::$nextRefundFailure = null;
    }

    /** Pre-set the outcome for a reference (used by tests). */
    public static function willReturn(string $reference, PaymentStatus $status): void
    {
        static::$outcomes[$reference] = $status;
        Cache::put(self::CACHE_PREFIX.$reference, ['status' => $status->value], 3600);
    }

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        static::$initiated[$request->reference] = $request;
        Cache::put(self::CACHE_PREFIX.$request->reference, [
            'status' => (static::$outcomes[$request->reference] ?? PaymentStatus::Initiated)->value,
            'amount' => $request->totalAmount()->paisa,
            'merchant' => $this->cfg('_merchant'),
            'success_url' => $this->successUrl($request->successUrl),
            'failure_url' => $this->failureUrl($request->failureUrl),
        ], 3600);

        $prefix = trim($this->global['routes']['prefix'] ?? 'epay', '/');

        return PaymentRedirect::get(url("/{$prefix}/fake/{$request->reference}"), $request->reference, 'FAKE-'.$request->reference);
    }

    public function referenceFromCallback(array $payload): ?string
    {
        return $payload['reference'] ?? null;
    }

    public function handleCallback(array $payload): PaymentResult
    {
        $ref = $payload['reference'] ?? '';
        if (($payload['signature'] ?? 'ok') !== 'ok') {
            throw InvalidSignatureException::for('fake');
        }
        $status = PaymentStatus::tryFrom($payload['status'] ?? '') ?? PaymentStatus::Pending;

        return $this->result($status, $ref, 'FAKE-'.$ref, isset($payload['amount']) ? Money::paisa((int) $payload['amount']) : null, $payload);
    }

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $state = Cache::get(self::CACHE_PREFIX.$reference);
        if (! $state) {
            return $this->result(PaymentStatus::NotFound, $reference, null, null, [], true);
        }
        $status = PaymentStatus::from($state['status']);
        $amount = isset($state['amount']) ? Money::paisa((int) $state['amount']) : null;
        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $amount, $reference);
        }

        return $this->result($status, $reference, 'FAKE-'.$reference, $amount, $state, true, null, null, $status === PaymentStatus::Completed ? now() : null);
    }

    /** Never reachable in production: the manager refuses to build this driver there. */
    public function verifyWebhookSignature(Request $request): bool
    {
        return true;
    }

    public function handleWebhook(Request $request): PaymentResult
    {
        return $this->verify((string) $request->input('reference'));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        if (static::$nextRefundFailure !== null) {
            [$message, static::$nextRefundFailure] = [static::$nextRefundFailure, null];

            return new RefundResult(false, $this->name(), $request->reference, null, $request->amount, $message);
        }
        $state = Cache::get(self::CACHE_PREFIX.$request->reference, []);
        $state['status'] = $request->isPartial() ? PaymentStatus::PartiallyRefunded->value : PaymentStatus::Refunded->value;
        Cache::put(self::CACHE_PREFIX.$request->reference, $state, 3600);

        return new RefundResult(true, $this->name(), $request->reference, 'FAKE-REFUND-'.$request->reference, $request->amount);
    }

    public function void(RefundRequest $request): RefundResult
    {
        return $this->refund($request);
    }

    /** Used by the fake checkout page. */
    public static function settle(string $reference, PaymentStatus $status): ?array
    {
        $state = Cache::get(self::CACHE_PREFIX.$reference);
        if (! $state) {
            return null;
        }
        $state['status'] = $status->value;
        Cache::put(self::CACHE_PREFIX.$reference, $state, 3600);

        return $state;
    }
}
