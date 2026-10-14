<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Enums\Provider;

/**
 * MOCO Digital Wallet.
 *
 * Endpoints (⚠ confirm with provider docs — sandbox is issued on request)
 *   sandbox : https://sandbox.moco.com.np/api/v1/merchant/initiate | /api/v1/merchant/inquiry
 *   live    : https://api.moco.com.np/api/v1/merchant/initiate     | /api/v1/merchant/inquiry
 *
 * Signature: HMAC-SHA256 hex over "merchantId|txnRef|amount". Return URL is unsigned.
 *
 * Research (2026-10): moco.com.np answers HTTP 403 and publishes no documentation; sandbox.moco.com.np does
 * not resolve. Every endpoint, field, signature and status here remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class MocoDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::Moco;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://sandbox.moco.com.np/api/v1/merchant/initiate', // ⚠ confirm with provider docs
                'status' => 'https://sandbox.moco.com.np/api/v1/merchant/inquiry', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.moco.com.np/api/v1/merchant/initiate', // ⚠ confirm with provider docs
                'status' => 'https://api.moco.com.np/api/v1/merchant/inquiry', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'merchant_id' => 'merchantId',
            'reference' => 'txnRef',
            'return_url' => 'successUrl',
            'cancel_url' => 'failureUrl',
            'redirect_url' => 'redirectUrl',
            'provider_reference' => 'mocoTxnId',
            'status' => 'txnStatus',
            'code' => 'responseCode',
        ]);
    }

    protected function callbackSignatureFields(): array
    {
        return [];
    }
}
