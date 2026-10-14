<?php

namespace Anil\EPay\Enums;

enum Channel: string
{
    case Wallet = 'wallet';
    case Bank = 'bank';
    case Card = 'card';
    case Testing = 'testing';
}
