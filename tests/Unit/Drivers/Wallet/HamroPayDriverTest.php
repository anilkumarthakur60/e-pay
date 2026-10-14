<?php

use Anil\EPay\Drivers\Wallet\HamroPayDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$hex = fn (string $m) => hash_hmac('sha256', $m, 'wallet-secret');

redirectWalletSuite([
    'driver' => 'hamropay',
    'class' => HamroPayDriver::class,
    'provider' => Provider::HamroPay,
    'initiate' => 'https://sandbox.hamropay.com/api/v1/payment/initiate',
    'status' => 'https://sandbox.hamropay.com/api/v1/payment/status',
    'live_initiate' => 'https://api.hamropay.com/api/v1/payment/initiate',
    'initiate_response' => ['success' => true, 'data' => ['redirect_url' => 'https://wallet.test/pay/XYZ', 'transaction_id' => 'W-TXN-1']],
    'status_response' => fn (string $status, $amount) => ['success' => true, 'data' => ['status' => $status, 'amount' => $amount, 'transaction_id' => 'W-TXN-1']],
    'paid_amount' => '110.00',
    'wrong_amount' => '999.00',
    'assert_initiate' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-HAMROPAY-1'
        && $r['amount'] === '110.00'
        && $r['signature'] === $hex('M-100|ORDER-HAMROPAY-1|110.00'),
    'assert_status' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-HAMROPAY-1'
        && $r['signature'] === $hex('M-100|ORDER-HAMROPAY-1'),
    'callback' => ['reference' => 'ORDER-HAMROPAY-1', 'status' => 'SUCCESS', 'amount' => '110.00', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => false,
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'EXPIRED' => PaymentStatus::Expired,
        'ODD' => PaymentStatus::Ambiguous,
    ],
]);
