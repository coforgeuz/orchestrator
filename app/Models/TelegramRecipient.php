<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramRecipient extends Model
{
    protected $fillable = [
        'chat_id',
        'username',
        'display_name',
        'enabled',
        'authorized_at',
    ];

    protected $casts = [
        'chat_id' => 'int',
        'enabled' => 'bool',
        'authorized_at' => 'datetime',
    ];
}
