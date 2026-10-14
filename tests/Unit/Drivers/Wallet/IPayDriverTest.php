<?php

use Anil\EPay\Drivers\Wallet\IPayDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$hex = fn (string $m) => hash_hmac('sha256', $m, 'wallet-secret');

redirectWalletSuite([
    'driver' => 'ipay',
    'class' => IPayDriver::class,
    'provider' => Provider::IPay,
    'initiate' => 'https://sandbox.ipay.com.np/api/v1/payment/initiate',
    'status' => 'https://sandbox.ipay.com.np/api/v1/payment/status',
    'live_initiate' => 'https://api.ipay.com.np/api/v1/payment/initiate',
    'initiate_response' => ['code' => '0', 'redirect_url' => 'https://wallet.test/pay/XYZ', 'ipay_txn_id' => 'W-TXN-1'],
    'status_response' => fn (string $status, $amount) => ['code' => '0', 'status' => $status, 'amount' => $amount, 'ipay_txn_id' => 'W-TXN-1'],
    'paid_amount' => '110.00',
    'wrong_amount' => '999.00',
    'assert_initiate' => fn (Request $r) => $r->hasHeader('Authorization', 'Bearer wallet-secret')
        && $r['merchant_id'] === 'M-100'
        && $r['merchant_txn_id'] === 'ORDER-IPAY-1'
        && $r['amount'] === '110.00'
        && $r['signature'] === $hex('M-100|ORDER-IPAY-1|110.00'),
    'assert_status' => fn (Request $r) => $r->hasHeader('Authorization', 'Bearer wallet-secret')
        && $r['merchant_txn_id'] === 'ORDER-IPAY-1'
        && $r['signature'] === $hex('M-100|ORDER-IPAY-1'),
    'callback' => ['merchant_txn_id' => 'ORDER-IPAY-1', 'status' => 'SUCCESS', 'amount' => '110.00', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => true,
    'callback_signature' => fn (array $p) => $hex("{$p['merchant_txn_id']}|{$p['amount']}|{$p['status']}"),
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'EXPIRED' => PaymentStatus::Expired,
        'NOT_FOUND' => PaymentStatus::NotFound,
        'ODD' => PaymentStatus::Ambiguous,
    ],
]);
