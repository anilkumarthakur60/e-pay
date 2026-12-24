<?php

namespace Anil\EPay\Enums;

enum Provider: string
{
    // Wallets
    case Esewa = 'esewa';
    case Khalti = 'khalti';
    case ImePay = 'imepay';
    case CellPay = 'cellpay';
    case NamastePay = 'namastepay';
    case CgPay = 'cgpay';
    case QPay = 'qpay';
    case MyPay = 'mypay';
    case Moco = 'moco';
    case HamroPay = 'hamropay';
    case IPay = 'ipay';

    // Bank / QR
    case ConnectIps = 'connectips';
    case Fonepay = 'fonepay';
    case NepalPayQr = 'nepalpayqr';

    // Cards
    case Cybersource = 'cybersource';
    case HimalayanBank = 'hbl';
    case NabilBank = 'nabil';
    case Sct = 'sct';
    case Nps = 'nps';

    // Testing
    case Fake = 'fake';
    case Log = 'log';

    public function channel(): Channel
    {
        return match ($this) {
            self::Esewa, self::Khalti, self::ImePay, self::CellPay, self::NamastePay,
            self::CgPay, self::QPay, self::MyPay, self::Moco, self::HamroPay, self::IPay => Channel::Wallet,
            self::ConnectIps, self::Fonepay, self::NepalPayQr => Channel::Bank,
            self::Cybersource, self::HimalayanBank, self::NabilBank, self::Sct, self::Nps => Channel::Card,
            self::Fake, self::Log => Channel::Testing,
        };
    }

    /**
     * True when the driver's endpoints and contracts were confirmed against official documentation
     * or a live sandbox. False means the integration is a best-effort placeholder that must be
     * confirmed with the provider's merchant kit before going live.
     *
     * Cybersource is shared by many banks, so each bank sets "verified" in config/epay.php.
     */
    public function isVerified(): bool
    {
        return match ($this) {
            self::Esewa, self::Khalti, self::ImePay, self::MyPay,
            self::ConnectIps, self::Fonepay, self::NepalPayQr,
            self::Nps,
            self::Fake, self::Log => true,
            default => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Esewa => 'eSewa',
            self::Khalti => 'Khalti',
            self::ImePay => 'IME Pay',
            self::CellPay => 'CellPay',
            self::NamastePay => 'Namaste Pay',
            self::CgPay => 'CG Pay',
            self::QPay => 'QPay',
            self::MyPay => 'MyPay',
            self::Moco => 'MOCO',
            self::HamroPay => 'Hamro Pay',
            self::IPay => 'iPay',
            self::ConnectIps => 'connectIPS',
            self::Fonepay => 'Fonepay',
            self::NepalPayQr => 'NepalPay QR',
            self::Cybersource => 'Card (Cybersource)',
            self::HimalayanBank => 'Himalayan Bank',
            self::NabilBank => 'Nabil Bank',
            self::Sct => 'SCT Card',
            self::Nps => 'Nepal Payment Solution',
            self::Fake => 'Fake',
            self::Log => 'Log',
        };
    }
}
