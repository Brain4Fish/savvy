<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BalanceAdjustment extends Model
{
    protected $fillable = ['date', 'balance_before', 'amount', 'comment'];

    protected $casts = [
        'balance_before' => 'float',
        'amount' => 'float',
    ];
}
