<?php

namespace Anil\EPay\Models;

use Anil\EPay\Concerns\HasPayments;
use Illuminate\Database\Eloquent\Model;

abstract class PaymentableModel extends Model
{
    use HasPayments;
}
