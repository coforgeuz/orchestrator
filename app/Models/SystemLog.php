<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SystemLog extends Model
{
    public const UPDATED_AT = null;

    public const SERVICE_POLLER = 'poller';
    public const SERVICE_QUEUE  = 'queue';

    protected $fillable = [
        'service',
        'level',
        'action',
        'message',
        'context',
    ];

    protected $casts = [
        'context'    => 'array',
        'created_at' => 'datetime',
    ];

    public function scopeForService(Builder $q, ?string $service): Builder
    {
        return $service ? $q->where('service', $service) : $q;
    }

    public function scopeForLevel(Builder $q, ?string $level): Builder
    {
        return $level ? $q->where('level', $level) : $q;
    }
}
