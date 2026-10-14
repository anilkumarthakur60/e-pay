<?php

use Anil\EPay\Drivers\Wallet\CgPayDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$b64 = fn (string $m) => base64_encode(hash_hmac('sha512', $m, 'wallet-secret', true));

redirectWalletSuite([
    'driver' => 'cgpay',
    'class' => CgPayDriver::class,
    'provider' => Provider::CgPay,
    'initiate' => 'https://sandbox.cgpay.com.np/api/merchant/v1/initiate',
    'status' => 'https://sandbox.cgpay.com.np/api/merchant/v1/status',
    'live_initiate' => 'https://api.cgpay.com.np/api/merchant/v1/initiate',
    'initiate_response' => ['code' => '00', 'message' => 'ok', 'data' => ['redirect_url' => 'https://wallet.test/pay/XYZ', 'transaction_id' => 'W-TXN-1']],
    'status_response' => fn (string $status, $amount) => ['code' => '00', 'data' => ['status' => $status, 'amount' => $amount, 'transaction_id' => 'W-TXN-1']],
    'paid_amount' => '110.00',
    'wrong_amount' => '999.00',
    'assert_initiate' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-CGPAY-1'
        && $r['amount'] === '110.00'
        && $r['signature'] === $b64('merchant_id=M-100,reference=ORDER-CGPAY-1,amount=110.00'),
    'assert_status' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-CGPAY-1'
        && $r['signature'] === $b64('merchant_id=M-100,reference=ORDER-CGPAY-1'),
    'callback' => ['reference' => 'ORDER-CGPAY-1', 'status' => 'SUCCESS', 'amount' => '110.00', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => true,
    'callback_signature' => fn (array $p) => $b64("reference={$p['reference']},amount={$p['amount']},status={$p['status']}"),
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'EXPIRED' => PaymentStatus::Expired,
        'REFUNDED' => PaymentStatus::Refunded,
        'NOT_FOUND' => PaymentStatus::NotFound,
        'ODD' => PaymentStatus::Ambiguous,
    ],
]);
