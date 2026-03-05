<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Signal extends Model
{
    protected $fillable = [
        'market',
        'interval',
        'type',
        'setup',
        'price',
        'reason',
        'timestamp',
    ];

    protected $casts = [
        'price'     => 'float',
        'timestamp' => 'datetime',
    ];
}
