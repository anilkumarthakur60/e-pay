<?php

use Anil\EPay\Drivers\Wallet\CellPayDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$hex = fn (string $m) => hash_hmac('sha256', $m, 'wallet-secret');

redirectWalletSuite([
    'driver' => 'cellpay',
    'class' => CellPayDriver::class,
    'provider' => Provider::CellPay,
    'initiate' => 'https://sandbox.cellpay.com.np/api/v1/merchant/payment/initiate',
    'status' => 'https://sandbox.cellpay.com.np/api/v1/merchant/payment/status',
    'live_initiate' => 'https://api.cellpay.com.np/api/v1/merchant/payment/initiate',
    'initiate_response' => ['code' => '0', 'message' => 'ok', 'payment_url' => 'https://wallet.test/pay/XYZ', 'txn_id' => 'W-TXN-1'],
    'status_response' => fn (string $status, $amount) => ['code' => '0', 'status' => $status, 'amount' => $amount, 'txn_id' => 'W-TXN-1'],
    'paid_amount' => '110.00',
    'wrong_amount' => '999.00',
    'assert_initiate' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-CELLPAY-1'
        && $r['amount'] === '110.00'
        && $r['return_url'] === 'https://shop.test/epay/callback/cellpay'
        && $r['cancel_url'] === 'https://shop.test/epay/cancel/cellpay'
        && $r['signature'] === $hex('M-100|ORDER-CELLPAY-1|110.00'),
    'assert_status' => fn (Request $r) => $r['merchant_id'] === 'M-100'
        && $r['reference'] === 'ORDER-CELLPAY-1'
        && $r['signature'] === $hex('M-100|ORDER-CELLPAY-1'),
    'callback' => ['reference' => 'ORDER-CELLPAY-1', 'status' => 'SUCCESS', 'amount' => '110.00', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => true,
    'callback_signature' => fn (array $p) => $hex("{$p['reference']}|{$p['amount']}|{$p['status']}"),
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'EXPIRED' => PaymentStatus::Expired,
        'REVERSED' => PaymentStatus::Refunded,
        'SOMETHING_NEW' => PaymentStatus::Ambiguous,
    ],
]);
