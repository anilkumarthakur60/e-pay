<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\Enums\Provider;

/**
 * Hamro Pay.
 *
 * Endpoints (⚠ confirm with provider docs — sandbox is issued on request)
 *   sandbox : https://sandbox.hamropay.com/api/v1/payment/initiate | /api/v1/payment/status
 *   live    : https://api.hamropay.com/api/v1/payment/initiate     | /api/v1/payment/status
 *
 * Signature: HMAC-SHA256 hex over "merchant_id|reference|amount".
 *
 * Research (2026-10): Hamro Pay publishes no official API documentation and sandbox.hamropay.com does not
 * resolve. A community (unofficial) integration describes a DIFFERENT API from the generic shape below:
 *   client API : https://uat-payclient.hamropatro.com/v1/checkout/sessionId  (create a checkout session)
 *                https://uat-payclient.hamropatro.com/v1/checkout/transaction (look a transaction up)
 *   gateway    : https://uat-checkout-pay.hamropatro.com/api/checkout        (customer-facing page)
 *   headers    : Client-Id, Client-API-Key, Signature = base64(HMAC-SHA512(comma-joined request values, client secret))
 *   statuses   : COMPLETED | FAILED | NOT_INITIATED | PENDING
 *   limits     : Rs 10 – 50,000 per transaction
 *   webhook    : POST to the merchant with the same Signature header
 * It is not adopted here until Hamro Pay confirms it; everything in this driver remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class HamroPayDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::HamroPay;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://sandbox.hamropay.com/api/v1/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://sandbox.hamropay.com/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://api.hamropay.com/api/v1/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://api.hamropay.com/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'redirect_url' => 'data.redirect_url',
            'status' => 'data.status',
            'provider_reference' => 'data.transaction_id',
            'paid_amount' => 'data.amount',
            'code' => 'success',
        ]);
    }

    protected function callbackSignatureFields(): array
    {
        return [];
    }
}
