<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Contracts\SupportsRefund;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\LineItem;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\DTO\RefundResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\GatewayException;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;

/**
 * Khalti ePayment (KPG-2).
 *
 * Official docs (verified 2026-10):
 *   https://docs.khalti.com/khalti-epayment/   initiate, return URL, lookup, status codes, errors
 *   https://docs.khalti.com/api/refund/        refund API
 *   https://docs.khalti.com/getting-started/   sandbox signup, test credentials, NPR 200 sandbox cap
 *
 * Endpoints
 *   sandbox : https://dev.khalti.com/api/v2/epayment/initiate/  |  .../epayment/lookup/
 *   live    : https://khalti.com/api/v2/epayment/initiate/      |  .../epayment/lookup/
 *   refund  : https://{dev.khalti.com|khalti.com}/api/merchant-transaction/{transaction_id}/refund/
 *
 * Flow: POST initiate (Authorization: Key {secret_key}) → redirect to payment_url →
 * GET return_url?pidx&status&purchase_order_id... (unsigned, hint only) → verify() POSTs lookup {pidx}.
 *
 * Lookup answers HTTP 200 for Completed/Pending/Initiated/Refunded/Partially Refunded and HTTP 400 for
 * Expired / User canceled (status is still in the body). An unknown pidx answers
 * {"detail": "Not found.", "error_key": "validation_error"} (HTTP code undocumented) → NOT_FOUND.
 *
 * Amounts are integers in paisa; Khalti enforces a minimum of 1000 paisa (Rs 10). Sandbox merchants cannot
 * receive more than NPR 200 per transaction. Payment links expire after 60 minutes in production.
 *
 * Refunds (SupportsRefund): the refund endpoint is keyed by Khalti's transaction_id (from lookup), not the pidx.
 * ⚠ The refund page documents the URL and body but not the HTTP method (POST assumed) and shows "amount" as
 * paisa in the text but as 50.00 in the example; the driver sends paisa, consistent with every other Khalti field.
 *
 * The `pidx` is the stable provider id. It is returned as PaymentRedirect::providerReference and as
 * PaymentResult::providerReference so that it is stored and available for lookup even when the user
 * never returns. Khalti's `transaction_id` / `tidx` are exposed via PaymentResult::meta and raw.
 *
 * Spec: requirement.md §6.2
 */
class KhaltiDriver extends AbstractDriver implements SupportsRefund
{
    public const MIN_AMOUNT_PAISA = 1000;

    public const SANDBOX_MAX_AMOUNT_PAISA = 20000;

    public function name(): Provider
    {
        return Provider::Khalti;
    }

    /** Khalti's test environment also refuses more than Rs 200. */
    public function amountLimits(): array
    {
        return [self::MIN_AMOUNT_PAISA, $this->mode->isLive() ? null : self::SANDBOX_MAX_AMOUNT_PAISA];
    }

    protected function capabilities(): array
    {
        return [Capability::Refund, Capability::PartialRefund];
    }

    public function requiredConfig(): array
    {
        return ['secret_key'];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://dev.khalti.com/api/v2/epayment/initiate/',
                'lookup' => 'https://dev.khalti.com/api/v2/epayment/lookup/',
                'refund' => 'https://dev.khalti.com/api/merchant-transaction/{transaction_id}/refund/',
            ],
            'live' => [
                'initiate' => 'https://khalti.com/api/v2/epayment/initiate/',
                'lookup' => 'https://khalti.com/api/v2/epayment/lookup/',
                'refund' => 'https://khalti.com/api/merchant-transaction/{transaction_id}/refund/',
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $total = $request->totalAmount();
        if ($total->paisa < self::MIN_AMOUNT_PAISA) {
            throw new GatewayException(sprintf('%s: amount must be at least %d paisa (Rs %s); got %d paisa.', $this->name()->label(), self::MIN_AMOUNT_PAISA, Money::paisa(self::MIN_AMOUNT_PAISA)->toCompactString(), $total->paisa), 'amount_too_small');
        }

        $body = [
            'return_url' => $this->successUrl($request->successUrl),
            'website_url' => (string) ($this->cfg('website_url') ?: (function_exists('url') ? url('/') : '')),
            'amount' => $total->paisa,
            'purchase_order_id' => $request->reference,
            'purchase_order_name' => $request->description,
        ];

        if ($request->customer) {
            $body['customer_info'] = array_filter([
                'name' => $request->customer->name,
                'email' => $request->customer->email,
                'phone' => $request->customer->phone,
            ], fn ($v) => $v !== null && $v !== '');
        }

        $breakdown = $this->amountBreakdown($request);
        if ($breakdown !== []) {
            $body['amount_breakdown'] = $breakdown;
        }

        if ($request->items !== []) {
            $body['product_details'] = array_map(fn (LineItem $i) => [
                'identity' => $i->identity,
                'name' => $i->name,
                'total_price' => $i->total()->paisa,
                'quantity' => $i->quantity,
                'unit_price' => $i->unitPrice->paisa,
            ], $request->items);
        }

        // merchant_* custom fields are echoed back by Khalti on the return URL.
        foreach ($request->meta as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'merchant_') && is_scalar($value)) {
                $body[$key] = $value;
            }
        }

        $response = $this->client()->post($this->endpoint('initiate'), $body);
        $data = $this->json($response, 'initiate');

        if ($response->failed() || empty($data['payment_url']) || empty($data['pidx'])) {
            $this->fail(
                'initiate failed: '.$this->errorMessage($data),
                (string) ($data['error_key'] ?? $response->status()),
                $data,
                $response->status(),
            );
        }

        $this->log('info', 'initiate', ['reference' => $request->reference, 'pidx' => $data['pidx'], 'amount' => $total->paisa]);

        $expiresAt = ! empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : null;

        return PaymentRedirect::get($data['payment_url'], $request->reference, (string) $data['pidx'], $expiresAt, ['expires_in' => $data['expires_in'] ?? null]);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        return isset($payload['purchase_order_id']) ? (string) $payload['purchase_order_id'] : null;
    }

    /**
     * GET return_url?pidx&transaction_id&tidx&amount&total_amount&mobile&status&purchase_order_id&purchase_order_name
     * Unsigned — treated purely as a hint; the controller always calls verify().
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $status = $this->mapStatus($payload['status'] ?? null);
        $amount = isset($payload['total_amount']) && is_numeric($payload['total_amount'])
            ? Money::paisa((int) $payload['total_amount'])
            : (isset($payload['amount']) && is_numeric($payload['amount']) ? Money::paisa((int) $payload['amount']) : null);

        return $this->result(
            $status,
            (string) ($payload['purchase_order_id'] ?? ''),
            isset($payload['pidx']) ? (string) $payload['pidx'] : null,
            $amount,
            $payload,
            false,
            isset($payload['status']) ? 'Khalti status: '.$payload['status'] : null,
            null,
            null,
            array_filter(['transaction_id' => $payload['transaction_id'] ?? null, 'tidx' => $payload['tidx'] ?? null, 'mobile' => $payload['mobile'] ?? null]),
        );
    }

    // ---------------------------------------------------------------- verify

    /**
     * POST lookup {pidx}. The pidx is taken from $context['provider_reference'], then
     * $context['callback']['pidx']; without one Khalti cannot look up the payment.
     */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $pidx = $context['provider_reference'] ?? $context['pidx'] ?? $context['callback']['pidx'] ?? null;
        if (! is_string($pidx) || $pidx === '') {
            $this->fail("verify() for [{$reference}] requires the Khalti pidx (pass context['provider_reference'] or context['callback']['pidx']); store the pidx returned by initiate().", 'missing_pidx');
        }

        $response = $this->client()->post($this->endpoint('lookup'), ['pidx' => $pidx]);
        $data = $this->json($response, 'lookup');

        if (! isset($data['status'])) {
            // Documented: {"detail": "Not found.", "error_key": "validation_error"} for an unknown pidx (HTTP code unspecified).
            if ($response->status() === 404 || $this->isNotFound($data)) {
                return $this->result(PaymentStatus::NotFound, $reference, $pidx, null, $data, true, $this->errorMessage($data));
            }
            $this->fail('lookup failed: '.$this->errorMessage($data), (string) ($data['error_key'] ?? $response->status()), $data, $response->status());
        }
        // Expired and User canceled are documented as HTTP 400 with the status in the body; fall through to mapStatus().

        $status = $this->mapStatus($data['status']);
        if (! empty($data['refunded']) && $status === PaymentStatus::Completed) {
            $status = PaymentStatus::Refunded;
        }

        $actual = isset($data['total_amount']) && is_numeric($data['total_amount']) ? Money::paisa((int) $data['total_amount']) : null;
        $fee = isset($data['fee']) && is_numeric($data['fee']) ? Money::paisa((int) $data['fee']) : null;

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            $status,
            $reference,
            (string) ($data['pidx'] ?? $pidx),
            $actual,
            $data,
            true,
            $status === PaymentStatus::Completed ? null : ('Khalti status: '.$data['status']),
            $fee,
            $status === PaymentStatus::Completed ? now() : null,
            array_filter(['transaction_id' => $data['transaction_id'] ?? null, 'refunded' => $data['refunded'] ?? null]),
        );
    }

    // ---------------------------------------------------------------- refund

    /**
     * POST /api/merchant-transaction/{transaction_id}/refund/  (docs.khalti.com/api/refund/)
     *
     * The transaction_id (not the pidx) keys the refund. It is taken from $request->meta['transaction_id'];
     * otherwise a lookup is run with $request->providerReference (the pidx) to obtain it.
     * Body: {} for a full wallet refund, {amount} (paisa) for a partial one; bank refunds additionally need
     * {mobile} — pass it as $request->meta['mobile'].
     */
    public function refund(RefundRequest $request): RefundResult
    {
        $transactionId = $request->meta['transaction_id'] ?? null;
        if (! is_string($transactionId) || $transactionId === '') {
            $transactionId = $this->transactionIdFromLookup($request);
        }

        $body = [];
        if ($request->amount !== null) {
            $body['amount'] = $request->amount->paisa;
        }
        if (! empty($request->meta['mobile'])) {
            $body['mobile'] = (string) $request->meta['mobile'];
        }

        $url = str_replace('{transaction_id}', rawurlencode($transactionId), $this->endpoint('refund'));
        $response = $this->client(retry: false)->post($url, $body === [] ? (object) [] : $body);
        $data = $this->json($response, 'refund');

        if ($response->failed()) {
            $this->fail('refund failed: '.$this->errorMessage($data), (string) ($data['error_key'] ?? $response->status()), $data, $response->status());
        }

        $this->log('info', 'refund', ['reference' => $request->reference, 'transaction_id' => $transactionId, 'amount' => $request->amount?->paisa]);

        return new RefundResult(
            true,
            $this->name(),
            $request->reference,
            $transactionId,
            $request->amount,
            isset($data['detail']) && is_string($data['detail']) ? $data['detail'] : null,
            $data,
        );
    }

    protected function transactionIdFromLookup(RefundRequest $request): string
    {
        $pidx = $request->providerReference ?? $request->meta['pidx'] ?? null;
        if (! is_string($pidx) || $pidx === '') {
            $this->fail("refund() for [{$request->reference}] requires meta['transaction_id'] or the pidx as providerReference.", 'missing_transaction_id');
        }

        $result = $this->verify($request->reference, null, ['provider_reference' => $pidx]);
        $transactionId = $result->meta['transaction_id'] ?? null;
        if (! is_string($transactionId) || $transactionId === '') {
            $this->fail("refund() for [{$request->reference}]: lookup returned no transaction_id (status {$result->status->value}).", 'missing_transaction_id', $result->raw);
        }

        return $transactionId;
    }

    // ---------------------------------------------------------------- helpers

    protected function isNotFound(array $data): bool
    {
        return isset($data['detail']) && is_string($data['detail']) && str_contains(strtolower($data['detail']), 'not found');
    }

    protected function client(bool $retry = true): PendingRequest
    {
        return $this->http($retry)->withHeaders(['Authorization' => 'Key '.$this->cfg('secret_key')]);
    }

    protected function mapStatus(?string $native): PaymentStatus
    {
        return match (strtolower(trim((string) $native))) {
            'completed' => PaymentStatus::Completed,
            'pending' => PaymentStatus::Pending,
            'initiated' => PaymentStatus::Initiated,
            'refunded' => PaymentStatus::Refunded,
            'partially refunded', 'partially_refunded' => PaymentStatus::PartiallyRefunded,
            'expired' => PaymentStatus::Expired,
            'user canceled', 'user cancelled', 'canceled', 'cancelled' => PaymentStatus::Cancelled,
            'failed' => PaymentStatus::Failed,
            default => PaymentStatus::Ambiguous,
        };
    }

    /** Khalti's optional amount_breakdown[] must sum to `amount`. */
    protected function amountBreakdown(PaymentRequest $request): array
    {
        if (! $request->taxAmount && ! $request->serviceCharge && ! $request->deliveryCharge) {
            return [];
        }
        $rows = [['label' => 'Amount', 'amount' => $request->amount->paisa]];
        foreach (['Tax' => $request->taxAmount, 'Service charge' => $request->serviceCharge, 'Delivery charge' => $request->deliveryCharge] as $label => $part) {
            if ($part && ! $part->isZero()) {
                $rows[] = ['label' => $label, 'amount' => $part->paisa];
            }
        }

        return $rows;
    }

    protected function errorMessage(array $data): string
    {
        if (isset($data['detail']) && is_string($data['detail'])) {
            return $data['detail'];
        }
        $parts = [];
        foreach ($data as $k => $v) {
            if ($k === 'error_key' || $k === 'status_code') {
                continue;
            }
            $parts[] = $k.': '.(is_array($v) ? implode(' ', array_map('strval', $v)) : (string) $v);
        }

        return $parts ? implode('; ', $parts) : 'unknown error';
    }
}
