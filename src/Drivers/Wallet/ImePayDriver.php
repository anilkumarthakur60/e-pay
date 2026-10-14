<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\PendingRequest;

/**
 * IME Pay Web Checkout.
 *
 * IME Pay publishes no REST reference. The authoritative public source is IME Pay's own WooCommerce (v1.1) and
 * WHMCS (v1.0) plugins distributed from developer.imepay.com.np (source: github.com/khalti/imepay-dev-docs,
 * content/assets/*.zip; developer.imepay.com.np now redirects to docs.khalti.com). Values marked "official plugin"
 * below were read from that code (verified 2026-10); values marked ⚠ come from community integrations only
 * (github.com/mukezhz/pay-np, AshishDhamalaAD/imepay, shirajp/imepay-laravel).
 *
 * Endpoints (official plugin)
 *   staging API : https://stg.imepay.com.np:7979/api/Web/{GetToken|Recheck}
 *   staging page: https://stg.imepay.com.np:7979/WebCheckout/Checkout
 *   live API    : https://payment.imepay.com.np:7979/api/Web/{GetToken|Recheck}
 *   live page   : https://payment.imepay.com.np:7979/WebCheckout/Checkout
 *   Confirm     : {API}/api/Web/Confirm  ⚠ community sources only; not used by the official plugins
 * TCP port 7979 must be reachable and IME Pay whitelists the merchant server IP.
 *
 * Headers on every API call (official plugin): Authorization: Basic base64(username:password),
 * Module: base64(module), Content-Type: application/json.
 *
 * Flow
 *   1. GetToken {MerchantCode, Amount ("110.00"), RefId} → {ResponseCode, ResponseDescription, TokenId}
 *   2. GET Checkout?data=base64("TokenId|MerchantCode|RefId|TranAmount|Method|RespUrl|CancelUrl")  (official WooCommerce plugin)
 *      The checkout page validates TokenId against MerchantCode, RefId and amount, then asks for wallet id, PIN and OTP.
 *   3. RespUrl receives either flat form fields ResponseCode, ResponseDescription, Msisdn, TransactionId, RefId,
 *      TranAmount [, TokenId] (official plugins, Method=POST) or data = base64("ResponseCode|ResponseDescription|
 *      Msisdn|TransactionId|RefId|TranAmount|TokenId") (⚠ community, Method=GET). Both are parsed.
 *   4. handleCallback() calls Confirm {TokenId, MerchantCode, RefId, TransactionId, Msisdn} on success
 *      (⚠ community sources state IME Pay reverses unconfirmed payments; the official plugins only call Recheck)
 *   5. verify() calls Recheck {MerchantCode, RefId, TokenId} (official plugin)
 *
 * Amounts are in rupees with two decimals. ResponseCode 0 = success (official plugin); the non-zero codes
 * 1 failed / 2 cancelled / 3 invalid are ⚠ unverified (one community source treats 3 as cancelled).
 *
 * Spec: requirement.md §6.3
 */
class ImePayDriver extends AbstractDriver
{
    public function name(): Provider
    {
        return Provider::ImePay;
    }

    public function requiredConfig(): array
    {
        return ['merchant_code', 'module', 'username', 'password'];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'token' => 'https://stg.imepay.com.np:7979/api/Web/GetToken', // official WooCommerce/WHMCS plugin
                'confirm' => 'https://stg.imepay.com.np:7979/api/Web/Confirm', // ⚠ community integrations only
                'recheck' => 'https://stg.imepay.com.np:7979/api/Web/Recheck', // official WooCommerce plugin
                'checkout' => 'https://stg.imepay.com.np:7979/WebCheckout/Checkout', // official WooCommerce/WHMCS plugin
            ],
            'live' => [
                'token' => 'https://payment.imepay.com.np:7979/api/Web/GetToken', // official WooCommerce/WHMCS plugin
                'confirm' => 'https://payment.imepay.com.np:7979/api/Web/Confirm', // ⚠ community integrations only
                'recheck' => 'https://payment.imepay.com.np:7979/api/Web/Recheck', // official WooCommerce plugin
                'checkout' => 'https://payment.imepay.com.np:7979/WebCheckout/Checkout', // official WooCommerce/WHMCS plugin
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        // The official plugins send the amount with two decimals and reuse the identical string in the checkout data.
        $amount = $request->totalAmount()->toDecimalString();

        $response = $this->client()->post($this->endpoint('token'), [
            'MerchantCode' => (string) $this->cfg('merchant_code'),
            'Amount' => $amount,
            'RefId' => $request->reference,
        ]);
        $data = $this->json($response, 'GetToken');

        if ($response->failed() || (string) ($data['ResponseCode'] ?? '') !== '0' || empty($data['TokenId'])) {
            $this->fail('GetToken failed: '.($data['ResponseDescription'] ?? 'unknown error'), isset($data['ResponseCode']) ? (string) $data['ResponseCode'] : null, $data, $response->status());
        }

        $token = (string) $data['TokenId'];
        $method = strtoupper((string) ($this->cfg('response_method') ?: 'POST')) === 'GET' ? 'GET' : 'POST';

        $payload = implode('|', [
            $token,
            (string) $this->cfg('merchant_code'),
            $request->reference,
            $amount,
            $method,
            $this->successUrl($request->successUrl),
            $this->failureUrl($request->failureUrl),
        ]);

        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $amount]);

        // Official WooCommerce plugin: browser is sent to Checkout?data=<base64> (GET).
        return PaymentRedirect::get($this->endpoint('checkout'), $request->reference, $token, null, [], ['data' => base64_encode($payload)]);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $parts = $this->decodeCallback($payload);

        return $parts['RefId'] ?? $payload['RefId'] ?? null;
    }

    /**
     * Decodes the callback (flat fields or `data`), then calls Confirm for successful payments BEFORE returning
     * (community sources: IME Pay auto-reverses unconfirmed payments). The result stays unverified; verify() runs Recheck.
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $parts = $this->decodeCallback($payload);

        if ($parts === null) {
            return $this->result(PaymentStatus::Cancelled, (string) ($payload['RefId'] ?? ''), null, null, $payload, false, 'No callback payload (user cancelled)');
        }

        $status = $this->mapStatus($parts['ResponseCode'] ?? null);
        $raw = $parts;

        if ($status === PaymentStatus::Completed) {
            if (! empty($parts['TokenId'])) {
                $raw['confirm'] = $this->confirm($parts);
            } else {
                // Flat-field callbacks (official plugins) carry no TokenId; Confirm cannot be built. verify() still runs Recheck.
                $this->log('warning', 'Callback without TokenId; Confirm skipped', ['reference' => $parts['RefId'] ?? null]);
            }
        }

        return $this->result(
            $status,
            (string) ($parts['RefId'] ?? ''),
            $parts['TokenId'] ?? null,
            $this->rupees($parts['TranAmount'] ?? null),
            $raw,
            false,
            $parts['ResponseDescription'] ?? null,
            null,
            null,
            array_filter(['transaction_id' => $parts['TransactionId'] ?? null, 'msisdn' => $parts['Msisdn'] ?? null]),
        );
    }

    // ---------------------------------------------------------------- verify

    /**
     * POST Recheck {MerchantCode, RefId, TokenId}. The TokenId comes from
     * $context['provider_reference'] (stored at initiate) or the decoded callback.
     */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $token = $context['provider_reference'] ?? $context['token'] ?? null;
        if (! $token && isset($context['callback']) && is_array($context['callback'])) {
            $token = $this->decodeCallback($context['callback'])['TokenId'] ?? null;
        }
        if (! is_string($token) || $token === '') {
            $this->fail("verify() for [{$reference}] requires the IME Pay TokenId (pass context['provider_reference']); store the token returned by initiate().", 'missing_token');
        }

        $response = $this->client()->post($this->endpoint('recheck'), [
            'MerchantCode' => (string) $this->cfg('merchant_code'),
            'RefId' => $reference,
            'TokenId' => $token,
        ]);
        $data = $this->json($response, 'Recheck');

        if ($response->failed() && ! isset($data['ResponseCode'])) {
            $this->fail('Recheck failed', (string) $response->status(), $data, $response->status());
        }

        $status = $this->mapStatus($data['ResponseCode'] ?? null);
        $actual = $this->rupees($data['TranAmount'] ?? null);

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            $status,
            (string) ($data['RefId'] ?? $reference),
            (string) ($data['TokenId'] ?? $token),
            $actual,
            $data,
            true,
            $data['ResponseDescription'] ?? null,
            null,
            $status === PaymentStatus::Completed ? now() : null,
            array_filter(['transaction_id' => $data['TransactionId'] ?? null, 'msisdn' => $data['Msisdn'] ?? null]),
        );
    }

    // ---------------------------------------------------------------- helpers

    protected function client(): PendingRequest
    {
        // Official plugins send the Module header base64-encoded.
        return $this->http()
            ->withBasicAuth((string) $this->cfg('username'), (string) $this->cfg('password'))
            ->withHeaders(['Module' => base64_encode((string) $this->cfg('module'))]);
    }

    /** POST Confirm {TokenId, MerchantCode, RefId, TransactionId, Msisdn}; throws GatewayException if IME Pay rejects it. */
    protected function confirm(array $parts): array
    {
        $response = $this->client()->post($this->endpoint('confirm'), [
            'TokenId' => $parts['TokenId'] ?? '',
            'MerchantCode' => (string) $this->cfg('merchant_code'),
            'RefId' => $parts['RefId'] ?? '',
            'TransactionId' => $parts['TransactionId'] ?? '',
            'Msisdn' => $parts['Msisdn'] ?? '',
        ]);
        $data = $this->json($response, 'Confirm');

        if ($response->failed() || (string) ($data['ResponseCode'] ?? '') !== '0') {
            $this->fail('Confirm failed: '.($data['ResponseDescription'] ?? 'unknown error'), isset($data['ResponseCode']) ? (string) $data['ResponseCode'] : null, $data, $response->status());
        }

        return $data;
    }

    public const CALLBACK_FIELDS = ['ResponseCode', 'ResponseDescription', 'Msisdn', 'TransactionId', 'RefId', 'TranAmount', 'TokenId'];

    /**
     * Flat form fields (ResponseCode, RefId, TransactionId, TranAmount, Msisdn ... as read by the official plugins)
     * or data = base64("ResponseCode|ResponseDescription|Msisdn|TransactionId|RefId|TranAmount|TokenId").
     */
    protected function decodeCallback(array $payload): ?array
    {
        if (array_key_exists('ResponseCode', $payload)) {
            $parts = [];
            foreach (self::CALLBACK_FIELDS as $key) {
                $parts[$key] = isset($payload[$key]) && is_scalar($payload[$key]) ? (string) $payload[$key] : null;
            }

            return $parts;
        }

        $raw = $payload['data'] ?? null;
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = base64_decode($raw, true);
        if ($decoded === false || ! str_contains($decoded, '|')) {
            return null;
        }
        $parts = explode('|', $decoded);
        if (count($parts) < count(self::CALLBACK_FIELDS)) {
            return null;
        }

        return array_combine(self::CALLBACK_FIELDS, array_slice($parts, 0, count(self::CALLBACK_FIELDS)));
    }

    protected function mapStatus(mixed $code): PaymentStatus
    {
        return match ((string) $code) {
            '0' => PaymentStatus::Completed,
            '1' => PaymentStatus::Failed,
            '2' => PaymentStatus::Cancelled,
            '3' => PaymentStatus::Failed,
            default => PaymentStatus::Ambiguous,
        };
    }

    protected function rupees(mixed $value): ?Money
    {
        return $value !== null && $value !== '' && is_numeric($value) ? Money::rupees((string) $value) : null;
    }
}
