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
        'labels',
        'class_override',
        'driver_id',
        'enabled',
    ];

    protected $casts = [
        'enabled' => 'bool',
        'labels'  => 'array',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(AiDriver::class, 'driver_id');
    }

    /**
     * Projects this agent is attached to (via any path). May yield
     * duplicates when an agent is attached to multiple paths in the
     * same project; call sites should `->unique('id')` if needed.
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'agent_project_path')
            ->withTimestamps();
    }

    public function projectPaths(): BelongsToMany
    {
        return $this->belongsToMany(ProjectPath::class, 'agent_project_path')
            ->withPivot('project_id')
            ->withTimestamps();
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
