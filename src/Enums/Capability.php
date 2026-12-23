<?php

namespace Anil\EPay\Enums;

enum Capability: string
{
    case Refund = 'refund';
    case PartialRefund = 'partial_refund';
    case Void = 'void';
    case Webhook = 'webhook';
    case Qr = 'qr';
    case Instruments = 'instruments';
}
