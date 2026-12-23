<?php

namespace Anil\EPay\Enums;

enum Provider: string
{
    // Wallets
    case Esewa = 'esewa';
    case Khalti = 'khalti';
    case ImePay = 'imepay';
    case PrabhuPay = 'prabhupay';
    case CellPay = 'cellpay';
    case NamastePay = 'namastepay';
    case CgPay = 'cgpay';
    case QPay = 'qpay';
    case MyPay = 'mypay';
    case Moco = 'moco';
    case HamroPay = 'hamropay';
    case PayWell = 'paywell';
    case IPay = 'ipay';

    // Bank / QR
    case ConnectIps = 'connectips';
    case Fonepay = 'fonepay';
    case Npi = 'npi';
    case NepalPayQr = 'nepalpayqr';

    // Cards
    case Cybersource = 'cybersource';
    case Sct = 'sct';
    case Nps = 'nps';

    // Testing
    case Fake = 'fake';
    case Log = 'log';

    public function channel(): Channel
    {
        return match ($this) {
            self::Esewa, self::Khalti, self::ImePay, self::PrabhuPay, self::CellPay, self::NamastePay,
            self::CgPay, self::QPay, self::MyPay, self::Moco, self::HamroPay, self::PayWell, self::IPay => Channel::Wallet,
            self::ConnectIps, self::Fonepay, self::Npi, self::NepalPayQr => Channel::Bank,
            self::Cybersource, self::Sct, self::Nps => Channel::Card,
            self::Fake, self::Log => Channel::Testing,
        };
    }

    /**
     * True when the driver's endpoints and contracts were confirmed against official documentation
     * or a live sandbox. False means the integration is a best-effort placeholder that must be
     * confirmed with the provider's merchant kit before going live.
     */
    public function isVerified(): bool
    {
        return match ($this) {
            self::Esewa, self::Khalti, self::ImePay, self::MyPay,
            self::ConnectIps, self::Fonepay, self::NepalPayQr,
            self::Cybersource, self::Nps,
            self::Fake, self::Log => true,
            default => false,
        };
    }

    /**
     * Cybersource is one gateway shared by many banks, so it is confirmed bank by bank:
     * an instance counts as verified only when that bank's use of Cybersource was confirmed.
     */
    public function isVerifiedFor(string $instance): bool
    {
        if ($this === self::Cybersource) {
            return in_array($instance, ['nicasia', 'gibl', 'laxmi'], true);
        }

        return $this->isVerified();
    }

    public function label(): string
    {
        return match ($this) {
            self::Esewa => 'eSewa',
            self::Khalti => 'Khalti',
            self::ImePay => 'IME Pay',
            self::PrabhuPay => 'Prabhu Pay',
            self::CellPay => 'CellPay',
            self::NamastePay => 'Namaste Pay',
            self::CgPay => 'CG Pay',
            self::QPay => 'QPay',
            self::MyPay => 'MyPay',
            self::Moco => 'MOCO',
            self::HamroPay => 'Hamro Pay',
            self::PayWell => 'PayWell',
            self::IPay => 'iPay',
            self::ConnectIps => 'connectIPS',
            self::Fonepay => 'Fonepay',
            self::Npi => 'NCHL NPI',
            self::NepalPayQr => 'NepalPay QR',
            self::Cybersource => 'Card (Cybersource)',
            self::Sct => 'SCT Card',
            self::Nps => 'Nepal Payment Solution',
            self::Fake => 'Fake',
            self::Log => 'Log',
        };
    }
}
