<?php

namespace App\Models;

use Anil\EPay\Concerns\HasPayments;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasPayments;

    protected $fillable = ['user_id', 'number', 'total_paisa'];

    protected $casts = ['total_paisa' => 'integer', 'paid_at' => 'datetime'];
}
