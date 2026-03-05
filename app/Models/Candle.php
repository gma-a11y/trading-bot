<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Candle extends Model
{
    protected $fillable = [
        'market',
        'interval',
        'open',
        'high',
        'low',
        'close',
        'volume',
        'timestamp',
    ];

    protected $casts = [
        'open'      => 'float',
        'high'      => 'float',
        'low'       => 'float',
        'close'     => 'float',
        'volume'    => 'float',
        'timestamp' => 'datetime',
    ];
}
