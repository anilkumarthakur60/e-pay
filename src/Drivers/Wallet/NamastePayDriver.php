<?php

namespace Anil\EPay\Drivers\Wallet;

use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\Provider;

/**
 * Namaste Pay (Nepal Digital Payments Co. / Nepal Telecom).
 *
 * Endpoints (⚠ confirm with provider docs — sandbox is issued on request)
 *   sandbox : https://uat.namastepay.com/merchant/api/v1/payment/initiate | /status
 *   live    : https://namastepay.com/merchant/api/v1/payment/initiate     | /status
 *
 * Amounts in paisa (integer). Signature: HMAC-SHA256 hex over "merchantId|orderId|amount".
 *
 * Research (2026-10): namastepay.com (Nepal Digital Payments Co.) publishes no developer documentation and
 * uat.namastepay.com does not resolve. Every endpoint, field, signature and status here remains ⚠ unverified.
 *
 * Spec: requirement.md §6.5
 */
class NamastePayDriver extends AbstractRedirectWalletDriver
{
    public function name(): Provider
    {
        return Provider::NamastePay;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://uat.namastepay.com/merchant/api/v1/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://uat.namastepay.com/merchant/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
            'live' => [
                'initiate' => 'https://namastepay.com/merchant/api/v1/payment/initiate', // ⚠ confirm with provider docs
                'status' => 'https://namastepay.com/merchant/api/v1/payment/status', // ⚠ confirm with provider docs
            ],
        ];
    }

    protected function fields(): array
    {
        return array_merge(parent::fields(), [
            'merchant_id' => 'merchantId',
            'reference' => 'orderId',
            'amount' => 'amount',
            'description' => 'remarks',
            'return_url' => 'returnUrl',
            'cancel_url' => 'cancelUrl',
            'customer_name' => 'customerName',
            'customer_phone' => 'customerMobile',
            'customer_email' => 'customerEmail',
            'redirect_url' => 'data.paymentUrl',
            'provider_reference' => 'data.transactionId',
            'paid_amount' => 'data.amount',
            'status' => 'data.status',
            'code' => 'code',
        ]);
    }

    /** Namaste Pay deals in paisa. */
    protected function amountValue(Money $money): string|int
    {
        return $money->paisa;
    }

    protected function parseAmount(mixed $value): ?Money
    {
        return $value !== null && $value !== '' && is_numeric($value) ? Money::paisa((int) $value) : null;
    }

    /** Return URL is unsigned; verify() is the source of truth. */
    protected function callbackSignatureFields(): array
    {
        return [];
    }
}
