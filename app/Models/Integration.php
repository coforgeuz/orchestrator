<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Integration extends Model
{
    use HasFactory;

    protected $fillable = [
        'provider',
        'mode',
        'label',
        'token',
        'status',
        'oauth_session_id',
        'meta',
        'last_used_at',
    ];

    protected $casts = [
        'meta' => 'array',
        'token' => 'encrypted',
        'last_used_at' => 'datetime',
    ];
}
