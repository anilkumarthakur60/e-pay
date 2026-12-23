<?php

namespace Anil\EPay;

use Anil\EPay\Contracts\PaymentGateway;

/**
 * Maps driver keys to implementation classes.
 * Drivers are registered lazily: a missing class simply isn't offered.
 */
final class DriverRegistry
{
    /** @return array<string, class-string<PaymentGateway>> */
    public static function all(): array
    {
        $map = [
            // wallets
            'esewa' => Drivers\Wallet\EsewaDriver::class,
            'khalti' => Drivers\Wallet\KhaltiDriver::class,
            'imepay' => Drivers\Wallet\ImePayDriver::class,
            'prabhupay' => Drivers\Wallet\PrabhuPayDriver::class,
            'cellpay' => Drivers\Wallet\CellPayDriver::class,
            'namastepay' => Drivers\Wallet\NamastePayDriver::class,
            'cgpay' => Drivers\Wallet\CgPayDriver::class,
            'qpay' => Drivers\Wallet\QPayDriver::class,
            'mypay' => Drivers\Wallet\MyPayDriver::class,
            'moco' => Drivers\Wallet\MocoDriver::class,
            'hamropay' => Drivers\Wallet\HamroPayDriver::class,
            'paywell' => Drivers\Wallet\PayWellDriver::class,
            'ipay' => Drivers\Wallet\IPayDriver::class,
            // bank
            'connectips' => Drivers\Bank\ConnectIpsDriver::class,
            'fonepay' => Drivers\Bank\FonepayDriver::class,
            'nepalpayqr' => Drivers\Bank\NepalPayQrDriver::class,
            // card
            'cybersource' => Drivers\Card\CybersourceDriver::class,
            'sct' => Drivers\Card\SctDriver::class,
            'nps' => Drivers\Card\NpsDriver::class,
            // testing
            'fake' => Drivers\Testing\FakeDriver::class,
            'log' => Drivers\Testing\LogDriver::class,
        ];

        return array_filter($map, fn ($class) => class_exists($class));
    }
}
