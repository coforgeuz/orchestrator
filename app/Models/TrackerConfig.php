<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrackerConfig extends Model
{
    protected $fillable = [
        'name',
        'type',
        'base_url',
        'email',
        'api_token',
        'account_id',
        'options',
        'enabled',
    ];

    protected $casts = [
        'options'   => 'array',
        'enabled'   => 'bool',
        'api_token' => 'encrypted',
    ];

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function agentIdentities(): HasMany
    {
        return $this->hasMany(AgentTrackerIdentity::class);
    }
}
