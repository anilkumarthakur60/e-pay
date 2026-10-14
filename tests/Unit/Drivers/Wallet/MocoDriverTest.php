<?php

use Anil\EPay\Drivers\Wallet\MocoDriver;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Illuminate\Http\Client\Request;

require_once __DIR__.'/RedirectWalletSuite.php';

$hex = fn (string $m) => hash_hmac('sha256', $m, 'wallet-secret');

redirectWalletSuite([
    'driver' => 'moco',
    'class' => MocoDriver::class,
    'provider' => Provider::Moco,
    'initiate' => 'https://sandbox.moco.com.np/api/v1/merchant/initiate',
    'status' => 'https://sandbox.moco.com.np/api/v1/merchant/inquiry',
    'live_initiate' => 'https://api.moco.com.np/api/v1/merchant/initiate',
    'initiate_response' => ['responseCode' => '000', 'redirectUrl' => 'https://wallet.test/pay/XYZ', 'mocoTxnId' => 'W-TXN-1'],
    'status_response' => fn (string $status, $amount) => ['responseCode' => '000', 'txnStatus' => $status, 'amount' => $amount, 'mocoTxnId' => 'W-TXN-1'],
    'paid_amount' => '110.00',
    'wrong_amount' => '999.00',
    'assert_initiate' => fn (Request $r) => $r['merchantId'] === 'M-100'
        && $r['txnRef'] === 'ORDER-MOCO-1'
        && $r['amount'] === '110.00'
        && $r['successUrl'] === 'https://shop.test/epay/callback/moco'
        && $r['failureUrl'] === 'https://shop.test/epay/cancel/moco'
        && $r['signature'] === $hex('M-100|ORDER-MOCO-1|110.00'),
    'assert_status' => fn (Request $r) => $r['merchantId'] === 'M-100'
        && $r['txnRef'] === 'ORDER-MOCO-1'
        && $r['signature'] === $hex('M-100|ORDER-MOCO-1'),
    'callback' => ['txnRef' => 'ORDER-MOCO-1', 'status' => 'SUCCESS', 'amount' => '110.00', 'transaction_id' => 'W-TXN-1'],
    'callback_signed' => false,
    'statuses' => [
        'SUCCESS' => PaymentStatus::Completed,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Cancelled,
        'TIMEOUT' => PaymentStatus::Expired,
        'ODD' => PaymentStatus::Ambiguous,
    ],
]);
