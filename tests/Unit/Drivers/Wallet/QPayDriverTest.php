<?php

use Anil\EPay\Drivers\Wallet\QPayDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$hex = fn (string $m) => hash_hmac('sha256', $m, 'wallet-secret');

redirectWalletSuite([
    'driver' => 'qpay',
    'class' => QPayDriver::class,
    'provider' => Provider::QPay,
    'initiate' => 'https://uat.qpay.com.np/api/v1/payment/request',
    'status' => 'https://uat.qpay.com.np/api/v1/payment/status',
    'live_initiate' => 'https://api.qpay.com.np/api/v1/payment/request',
    'initiate_response' => ['code' => '0', 'checkout_url' => 'https://wallet.test/pay/XYZ', 'qpay_txn_id' => 'W-TXN-1'],
    'status_response' => fn (string $status, $amount) => ['code' => '0', 'status' => $status, 'amount' => $amount, 'qpay_txn_id' => 'W-TXN-1'],
    'paid_amount' => '110.00',
    'wrong_amount' => '999.00',
    'assert_initiate' => fn (Request $r) => $r->hasHeader('X-API-KEY', 'M-100')
        && $r['merchant_id'] === 'M-100'
        && $r['order_id'] === 'ORDER-QPAY-1'
        && $r['amount'] === '110.00'
        && $r['signature'] === $hex('M-100|ORDER-QPAY-1|110.00'),
    'assert_status' => fn (Request $r) => $r->hasHeader('X-API-KEY', 'M-100')
        && $r['order_id'] === 'ORDER-QPAY-1'
        && $r['signature'] === $hex('M-100|ORDER-QPAY-1'),
    'callback' => ['order_id' => 'ORDER-QPAY-1', 'status' => 'SUCCESS', 'amount' => '110.00', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => true,
    'callback_signature' => fn (array $p) => $hex("{$p['order_id']}|{$p['amount']}|{$p['status']}"),
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'EXPIRED' => PaymentStatus::Expired,
        'ODD' => PaymentStatus::Ambiguous,
    ],
]);
