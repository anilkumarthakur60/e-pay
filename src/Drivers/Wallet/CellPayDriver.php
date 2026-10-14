<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;

/**
 * CellPay (Cellcom).
 *
 * Endpoints (⚠ confirm with provider docs — merchant documentation is issued on request)
 *   sandbox : https://sandbox.cellpay.com.np/api/v1/merchant/payment/initiate | /status
 *   live    : https://api.cellpay.com.np/api/v1/merchant/payment/initiate     | /status
 *
 * Signature: HMAC-SHA256 hex over "merchant_id|reference|amount". Return URL carries reference, status, amount, signature.
 *
 * Research (2026-10): Cellcom publishes only a Flutter SDK; merchant API documentation is issued by
 * support@cellcom on request. api.cellpay.com.np resolves, sandbox.cellpay.com.np does not, so nothing below
 * could be probed. Every endpoint, field, signature and status here remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class CellPayDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::CellPay;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://sandbox.cellpay.com.np/api/v1/merchant/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://sandbox.cellpay.com.np/api/v1/merchant/payment/status', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.cellpay.com.np/api/v1/merchant/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://api.cellpay.com.np/api/v1/merchant/payment/status', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'redirect_url' => 'payment_url',
            'provider_reference' => 'txn_id',
            'paid_amount' => 'amount',
        ]);
    }

    protected function statusMap(): array
    {
        return parent::statusMap() + ['REVERSED' => PaymentStatus::Refunded];
    }
}
