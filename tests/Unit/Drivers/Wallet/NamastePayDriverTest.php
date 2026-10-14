<?php

use Anil\EPay\Drivers\Wallet\NamastePayDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$hex = fn (string $m) => hash_hmac('sha256', $m, 'wallet-secret');

redirectWalletSuite([
    'driver' => 'namastepay',
    'class' => NamastePayDriver::class,
    'provider' => Provider::NamastePay,
    'initiate' => 'https://uat.namastepay.com/merchant/api/v1/payment/initiate',
    'status' => 'https://uat.namastepay.com/merchant/api/v1/payment/status',
    'live_initiate' => 'https://namastepay.com/merchant/api/v1/payment/initiate',
    'initiate_response' => ['code' => '0', 'message' => 'ok', 'data' => ['paymentUrl' => 'https://wallet.test/pay/XYZ', 'transactionId' => 'W-TXN-1']],
    'status_response' => fn (string $status, $amount) => ['code' => '0', 'data' => ['status' => $status, 'amount' => $amount, 'transactionId' => 'W-TXN-1']],
    'paid_amount' => 11000,
    'wrong_amount' => 99900,
    'assert_initiate' => fn (Request $r) => $r['merchantId'] === 'M-100'
        && $r['orderId'] === 'ORDER-NAMASTEPAY-1'
        && $r['amount'] === 11000
        && $r['remarks'] === 'Test order'
        && $r['returnUrl'] === 'https://shop.test/epay/callback/namastepay'
        && $r['cancelUrl'] === 'https://shop.test/epay/cancel/namastepay'
        && $r['signature'] === $hex('M-100|ORDER-NAMASTEPAY-1|11000'),
    'assert_status' => fn (Request $r) => $r['merchantId'] === 'M-100'
        && $r['orderId'] === 'ORDER-NAMASTEPAY-1'
        && $r['signature'] === $hex('M-100|ORDER-NAMASTEPAY-1'),
    'callback' => ['orderId' => 'ORDER-NAMASTEPAY-1', 'status' => 'SUCCESS', 'amount' => '11000', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => false,
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'EXPIRED' => PaymentStatus::Expired,
        'REFUNDED' => PaymentStatus::Refunded,
        'UNKNOWN_STATE' => PaymentStatus::Ambiguous,
    ],
]);
