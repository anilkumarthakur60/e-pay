<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Enums\Provider;

/**
 * iPay.
 *
 * Endpoints (⚠ confirm with provider docs — sandbox is issued on request)
 *   sandbox : https://sandbox.ipay.com.np/api/v1/payment/initiate | /api/v1/payment/status
 *   live    : https://api.ipay.com.np/api/v1/payment/initiate     | /api/v1/payment/status
 *
 * Signature: HMAC-SHA256 hex over "merchant_id|reference|amount". Bearer token = secret_key.
 *
 * Research (2026-10): ipay.com.np (operated by Muncha) publishes no developer documentation and
 * sandbox.ipay.com.np does not resolve. Every endpoint, field, signature and status here remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class IPayDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::IPay;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://sandbox.ipay.com.np/api/v1/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://sandbox.ipay.com.np/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.ipay.com.np/api/v1/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://api.ipay.com.np/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'reference' => 'merchant_txn_id',
            'redirect_url' => 'redirect_url',
            'provider_reference' => 'ipay_txn_id',
        ]);
    }

    protected function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->cfg('secret_key')];
    }
}
