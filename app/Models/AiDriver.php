<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiDriver extends Model
{
    protected $fillable = [
        'name',
        'transport',
        'provider',
        'model',
        'api_key',
        'binary',
        'args',
        'timeout',
        'is_default',
        'enabled',
    ];

    protected $casts = [
        'args'       => 'array',
        'timeout'    => 'int',
        'is_default' => 'bool',
        'enabled'    => 'bool',
        'api_key'    => 'encrypted',
    ];
}
