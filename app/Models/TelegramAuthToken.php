<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TelegramAuthToken extends Model
{
    protected $fillable = [
        'token',
        'label',
        'expires_at',
        'consumed_at',
        'consumed_by_chat_id',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'consumed_by_chat_id' => 'int',
    ];

    public function scopeUnconsumed(Builder $q): Builder
    {
        return $q->whereNull('consumed_at');
    }

    public function scopeUnexpired(Builder $q): Builder
    {
        return $q->where(function (Builder $w): void {
            $w->whereNull('expires_at')->orWhere('expires_at', '>', now());
        });
    }
}
