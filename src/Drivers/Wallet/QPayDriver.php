<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Enums\Provider;

/**
 * QPay.
 *
 * Endpoints (⚠ confirm with provider docs — sandbox is issued on request)
 *   sandbox : https://uat.qpay.com.np/api/v1/payment/request | /api/v1/payment/status
 *   live    : https://api.qpay.com.np/api/v1/payment/request | /api/v1/payment/status
 *
 * Signature: HMAC-SHA256 hex over "merchant_id|reference|amount". Sends X-API-KEY header = merchant_id.
 *
 * Research (2026-10): QPay publishes no API documentation (contact qpay.com.np/contact, +977-9861493364);
 * uat.qpay.com.np does not resolve. Every endpoint, field, signature and status here remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class QPayDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::QPay;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://uat.qpay.com.np/api/v1/payment/request', // ⚠ confirm with provider docs
                'status' => 'https://uat.qpay.com.np/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.qpay.com.np/api/v1/payment/request', // ⚠ confirm with provider docs
                'status' => 'https://api.qpay.com.np/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'reference' => 'order_id',
            'redirect_url' => 'checkout_url',
            'provider_reference' => 'qpay_txn_id',
        ]);
    }

    protected function headers(): array
    {
        return ['X-API-KEY' => (string) $this->cfg('merchant_id')];
    }
}
