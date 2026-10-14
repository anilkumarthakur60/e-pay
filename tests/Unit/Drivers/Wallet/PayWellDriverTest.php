<?php

use Anil\EPay\Drivers\Wallet\PayWellDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$b64 = fn (string $m) => base64_encode(hash_hmac('sha256', $m, 'wallet-secret', true));

redirectWalletSuite([
    'driver' => 'paywell',
    'class' => PayWellDriver::class,
    'provider' => Provider::PayWell,
    'initiate' => 'https://sandbox.paywell.com.np/api/v1/merchant/initiate',
    'status' => 'https://sandbox.paywell.com.np/api/v1/merchant/status',
    'live_initiate' => 'https://api.paywell.com.np/api/v1/merchant/initiate',
    'initiate_response' => ['code' => '0', 'payment_url' => 'https://wallet.test/pay/XYZ', 'paywell_ref' => 'W-TXN-1'],
    'status_response' => fn (string $status, $amount) => ['code' => '0', 'status' => $status, 'amount' => $amount, 'paywell_ref' => 'W-TXN-1'],
    'paid_amount' => '110.00',
    'wrong_amount' => '999.00',
    'assert_initiate' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-PAYWELL-1'
        && $r['amount'] === '110.00'
        && $r['signature'] === $b64('M-100|ORDER-PAYWELL-1|110.00|https://shop.test/epay/callback/paywell'),
    'assert_status' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-PAYWELL-1'
        && $r['signature'] === $b64('M-100|ORDER-PAYWELL-1'),
    'callback' => ['reference' => 'ORDER-PAYWELL-1', 'status' => 'SUCCESS', 'amount' => '110.00', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => true,
    'callback_signature' => fn (array $p) => $b64("{$p['reference']}|{$p['amount']}|{$p['status']}"),
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'EXPIRED' => PaymentStatus::Expired,
        'ODD' => PaymentStatus::Ambiguous,
    ],
]);
