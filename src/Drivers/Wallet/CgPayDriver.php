<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Enums\Provider;
use Anil\EPay\Signers\HmacSigner;

/**
 * CG Pay (Chaudhary Group).
 *
 * Endpoints (⚠ confirm with provider docs — sandbox is issued on request)
 *   sandbox : https://sandbox.cgpay.com.np/api/merchant/v1/initiate | /status
 *   live    : https://api.cgpay.com.np/api/merchant/v1/initiate     | /status
 *
 * Signature: HMAC-SHA512 base64 over "merchant_id=..,reference=..,amount=..".
 *
 * Research (2026-10): merchant onboarding is via cgpay.com.np/Home/SignUp and support@cgpay.com.np; no public
 * API documentation exists and sandbox.cgpay.com.np does not resolve. Every endpoint, field, signature and
 * status here remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class CgPayDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::CgPay;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://sandbox.cgpay.com.np/api/merchant/v1/initiate', // ⚠ confirm with provider docs
                'status' => 'https://sandbox.cgpay.com.np/api/merchant/v1/status', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.cgpay.com.np/api/merchant/v1/initiate', // ⚠ confirm with provider docs
                'status' => 'https://api.cgpay.com.np/api/merchant/v1/status', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'redirect_url' => 'data.redirect_url',
            'provider_reference' => 'data.transaction_id',
            'paid_amount' => 'data.amount',
            'status' => 'data.status',
        ]);
    }

    protected function canonical(array $data, array $names): string
    {
        return HmacSigner::canonical($data, $names);
    }

    protected function signer(): HmacSigner
    {
        return HmacSigner::sha512((string) $this->cfg('secret_key'));
    }

    protected function sign(string $message): string
    {
        return $this->signer()->base64($message);
    }

    protected function signatureMatches(string $message, string $signature): bool
    {
        return $this->signer()->verifyBase64($message, $signature);
    }
}
