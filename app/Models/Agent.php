<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Agent extends Model
{
    protected $fillable = [
        'name',
        'role',
        'skill',
        'class_override',
        'driver_id',
        'enabled',
    ];

    protected $casts = [
        'enabled' => 'bool',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(AiDriver::class, 'driver_id');
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'agent_project')->withTimestamps();
    }

    public function identities(): HasMany
    {
        return $this->hasMany(AgentTrackerIdentity::class);
    }

    public function identityFor(TrackerConfig $tracker): ?AgentTrackerIdentity
    {
        return $this->identities()->where('tracker_config_id', $tracker->id)->first();
    }
}
