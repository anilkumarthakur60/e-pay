<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Enums\Provider;
use Anil\EPay\Signers\HmacSigner;

/**
 * PayWell.
 *
 * Endpoints (⚠ confirm with provider docs — sandbox is issued on request)
 *   sandbox : https://sandbox.paywell.com.np/api/v1/merchant/initiate | /api/v1/merchant/status
 *   live    : https://api.paywell.com.np/api/v1/merchant/initiate     | /api/v1/merchant/status
 *
 * Signature: HMAC-SHA256 base64 over "merchant_id|reference|amount|return_url".
 *
 * Research (2026-10): paywell.com.np does not resolve and no documentation or merchant contact could be found;
 * sandbox.paywell.com.np does not resolve either. Every endpoint, field, signature and status here remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class PayWellDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::PayWell;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://sandbox.paywell.com.np/api/v1/merchant/initiate', // ⚠ confirm with provider docs
                'status' => 'https://sandbox.paywell.com.np/api/v1/merchant/status', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.paywell.com.np/api/v1/merchant/initiate', // ⚠ confirm with provider docs
                'status' => 'https://api.paywell.com.np/api/v1/merchant/status', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'redirect_url' => 'payment_url',
            'provider_reference' => 'paywell_ref',
        ]);
    }

    protected function signatureFields(): array
    {
        return ['merchant_id', 'reference', 'amount', 'return_url'];
    }

    protected function sign(string $message): string
    {
        return $this->signer()->base64($message);
    }

    protected function signatureMatches(string $message, string $signature): bool
    {
        return $this->signer()->verifyBase64($message, $signature);
    }

    protected function signer(): HmacSigner
    {
        return HmacSigner::sha256((string) $this->cfg('secret_key'));
    }
}
