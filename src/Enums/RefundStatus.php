<?php

namespace Anil\EPay\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Unknown = 'unknown';
}
