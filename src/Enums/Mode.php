<?php

namespace Anil\EPay\Enums;

enum Mode: string
{
    case Sandbox = 'sandbox';
    case Live = 'live';

    public function isLive(): bool
    {
        return $this === self::Live;
    }
}
