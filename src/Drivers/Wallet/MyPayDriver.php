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
use Illuminate\Http\Client\PendingRequest;

/**
 * MyPay (Smart Digital Nepal) merchant payments API.
 *
 * Official docs (verified 2026-10): https://docs.mypay.com.np/merchants
 * The sandbox was probed against the published sandbox API key; the endpoints, field names and
 * envelopes below are what the docs state and what the sandbox answered.
 *
 * Endpoints
 *   sandbox : https://stagingapi1.mypay.com.np/api/use-mypay-payments | /api/use-mypay-payments-status
 *   live    : https://smartdigitalnepal.com/api/use-mypay-payments    | /api/use-mypay-payments-status
 *
 * Headers: `API_KEY: {secret_key}` on every call, JSON body. There is no request signature: the merchant
 * UserName / Password travel in the initiate body together with MerchantId.
 *
 * Flow
 *   1. POST use-mypay-payments {OrderId, Amount ("110.00"), UserName, Password, MerchantId, ReturnUrl, Remarks}
 *      → {MerchantTransactionId, RedirectURL, Message, ReponseCode: 1, status: true}   (sic: "ReponseCode")
 *      Errors come back as HTTP 400 {status: false, ReponseCode: 3, Message}.
 *      OrderId must be at least 6 characters (sandbox rejects shorter ids) → GatewayException 'invalid_reference'.
 *   2. The customer pays on RedirectURL. MyPay sends the browser to
 *      ReturnUrl?GatewayTransactionId=&MerchantTransactionId=&TrnxId=   (TrnxId = our OrderId)
 *      The query string is unsigned and has the same shape on success and on cancel, so handleCallback() only
 *      yields PENDING (unverified); verify() is the sole source of truth.
 *   3. POST use-mypay-payments-status {MerchantTransactionId} (or {GatewayTransactionId})
 *      → {..., Status: 1|2|3|4|5, Message}
 *         1 Success → COMPLETED · 2 Failed → FAILED · 3 Cancelled → CANCELLED · 4 Pending → PENDING ·
 *         5 Incomplete → PENDING · anything else → AMBIGUOUS. HTTP 400 "Order Not Found" → NOT_FOUND.
 *
 * Amount caveat: the status response carries NO amount, so the paid amount cannot be asserted against the
 * provider. When $expectedAmount is given and the status is COMPLETED, verify() returns the expected amount as
 * `amount` and sets meta['amount_unverified'] = true. Callers that need a hard amount guarantee must compare the
 * amount they sent at initiate (recorded on the transaction) with what the order expects.
 *
 * Spec: requirement.md §6.5
 */
class MyPayDriver extends AbstractDriver
{
    public const MIN_ORDER_ID_LENGTH = 6;

    public function name(): Provider
    {
        return Provider::MyPay;
    }

    public function requiredConfig(): array
    {
        return ['merchant_id', 'secret_key', 'username', 'password'];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://stagingapi1.mypay.com.np/api/use-mypay-payments',
                'status' => 'https://stagingapi1.mypay.com.np/api/use-mypay-payments-status',
            ],
            'live' => [
                'initiate' => 'https://smartdigitalnepal.com/api/use-mypay-payments',
                'status' => 'https://smartdigitalnepal.com/api/use-mypay-payments-status',
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    /**
     * POST use-mypay-payments → GET redirect to RedirectURL. providerReference = MerchantTransactionId (store it;
     * verify() looks the transaction up by it).
     */
    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        if (strlen($request->reference) < self::MIN_ORDER_ID_LENGTH) {
            throw new GatewayException(
                sprintf('%s: OrderId [%s] must be at least %d characters.', $this->name()->label(), $request->reference, self::MIN_ORDER_ID_LENGTH),
                'invalid_reference',
            );
        }

        $response = $this->client()->post($this->endpoint('initiate'), [
            'OrderId' => $request->reference,
            'Amount' => $request->totalAmount()->toDecimalString(),
            'UserName' => (string) $this->cfg('username'),
            'Password' => (string) $this->cfg('password'),
            'MerchantId' => (string) $this->cfg('merchant_id'),
            'ReturnUrl' => $this->successUrl($request->successUrl),
            'Remarks' => $request->description,
        ]);
        $data = $this->json($response, 'use-mypay-payments');

        $url = $data['RedirectURL'] ?? null;
        if ($response->failed() || ! $this->isOk($data) || ! is_string($url) || $url === '') {
            $this->fail('initiate failed: '.($data['Message'] ?? 'no RedirectURL in response'), $this->codeOf($data), $data, $response->status());
        }

        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $request->totalAmount()->toDecimalString()]);

        $mtid = $data['MerchantTransactionId'] ?? null;

        return PaymentRedirect::get($url, $request->reference, is_scalar($mtid) ? (string) $mtid : null);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload['TrnxId'] ?? null;

        return is_scalar($ref) && (string) $ref !== '' ? (string) $ref : null;
    }

    /**
     * GET ReturnUrl?GatewayTransactionId=&MerchantTransactionId=&TrnxId=
     * Unsigned and identical on success and cancel → always PENDING, never verified. Run verify().
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $mtid = $payload['MerchantTransactionId'] ?? null;
        $gtid = $payload['GatewayTransactionId'] ?? null;

        return $this->result(
            PaymentStatus::Pending,
            (string) ($this->referenceFromCallback($payload) ?? ''),
            is_scalar($mtid) && (string) $mtid !== '' ? (string) $mtid : null,
            null,
            $payload,
            false,
            'MyPay return URL carries no status; verify() required',
            null,
            null,
            is_scalar($gtid) && (string) $gtid !== '' ? ['gateway_transaction_id' => (string) $gtid] : [],
        );
    }

    // ---------------------------------------------------------------- verify

    /**
     * POST use-mypay-payments-status {MerchantTransactionId} or {GatewayTransactionId}.
     *
     * The id is resolved from, in order:
     *   1. $context['provider_reference']                   (MerchantTransactionId stored at initiate)
     *   2. $context['callback']['MerchantTransactionId']
     *   3. $context['callback']['GatewayTransactionId']
     * MyPay cannot look a transaction up by OrderId alone, so without one a GatewayException is thrown.
     *
     * No amount is returned by MyPay: see the class comment about meta['amount_unverified'].
     */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $body = $this->statusBody($context)
            ?? $this->fail('verify() requires the MerchantTransactionId (pass context[provider_reference] or context[callback]).', 'missing_provider_reference');

        $response = $this->client()->post($this->endpoint('status'), $body);
        $data = $this->json($response, 'use-mypay-payments-status');

        $native = $data['Status'] ?? null;
        if ($native === null || ! is_numeric($native)) {
            $message = (string) ($data['Message'] ?? '');
            if ($response->status() === 404 || str_contains(strtolower($message), 'not found')) {
                return $this->result(PaymentStatus::NotFound, $reference, $body['MerchantTransactionId'] ?? null, null, $data, true, $message !== '' ? $message : null);
            }
            $this->fail('status check failed: '.($message !== '' ? $message : 'no Status in response'), $this->codeOf($data), $data, $response->status());
        }

        $status = $this->mapStatus((int) $native);
        $mtid = $data['MerchantTransactionId'] ?? $body['MerchantTransactionId'] ?? $context['provider_reference'] ?? null;
        $meta = [];
        $amount = null;

        if ($status === PaymentStatus::Completed && $expectedAmount !== null) {
            // MyPay's status API carries no amount, so equality cannot be asserted against the provider.
            $amount = $expectedAmount;
            $meta['amount_unverified'] = true;
        }
        if (isset($data['GatewayTransactionId']) && is_scalar($data['GatewayTransactionId'])) {
            $meta['gateway_transaction_id'] = (string) $data['GatewayTransactionId'];
        }

        return $this->result(
            $status,
            $reference,
            is_scalar($mtid) ? (string) $mtid : null,
            $amount,
            $data,
            true,
            $status === PaymentStatus::Completed ? null : 'MyPay status: '.$native.(isset($data['Message']) ? ' ('.$data['Message'].')' : ''),
            null,
            $status === PaymentStatus::Completed ? now() : null,
            $meta,
        );
    }

    // ---------------------------------------------------------------- helpers

    protected function client(): PendingRequest
    {
        return $this->http()->withHeaders(['API_KEY' => (string) $this->cfg('secret_key')]);
    }

    /** Documented success envelope: status === true and ReponseCode === 1. */
    protected function isOk(array $data): bool
    {
        if (array_key_exists('status', $data) && $data['status'] === false) {
            return false;
        }
        $code = $data['ReponseCode'] ?? $data['ResponseCode'] ?? null;

        return $code === null || (int) $code === 1;
    }

    protected function codeOf(array $data): ?string
    {
        $code = $data['ReponseCode'] ?? $data['ResponseCode'] ?? null;

        return is_scalar($code) ? (string) $code : null;
    }

    /** @return array{MerchantTransactionId: string}|array{GatewayTransactionId: string}|null */
    protected function statusBody(array $context): ?array
    {
        $cb = is_array($context['callback'] ?? null) ? $context['callback'] : [];

        foreach ([$context['provider_reference'] ?? null, $cb['MerchantTransactionId'] ?? null] as $mtid) {
            if (is_scalar($mtid) && (string) $mtid !== '') {
                return ['MerchantTransactionId' => (string) $mtid];
            }
        }
        $gtid = $cb['GatewayTransactionId'] ?? null;
        if (is_scalar($gtid) && (string) $gtid !== '') {
            return ['GatewayTransactionId' => (string) $gtid];
        }

        return null;
    }

    /** Documented Status values: 1 Success, 2 Failed, 3 Cancelled, 4 Pending, 5 Incomplete. */
    protected function mapStatus(int $native): PaymentStatus
    {
        return match ($native) {
            1 => PaymentStatus::Completed,
            2 => PaymentStatus::Failed,
            3 => PaymentStatus::Cancelled,
            4, 5 => PaymentStatus::Pending,
            default => PaymentStatus::Ambiguous,
        };
    }
}
