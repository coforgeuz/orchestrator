<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    protected $fillable = [
        'name',
        'tracker_config_id',
        'tracker_project_key',
        'jql_template',
        'min_priorities',
        'enabled',
    ];

    protected $casts = [
        'min_priorities' => 'array',
        'enabled'        => 'bool',
    ];

    public function trackerConfig(): BelongsTo
    {
        return $this->belongsTo(TrackerConfig::class);
    }

    public function paths(): HasMany
    {
        return $this->hasMany(ProjectPath::class);
    }

    /**
     * Agents attached to any path on this project. May yield the same
     * agent multiple times when eager-loaded (one row per path); call
     * sites should `->unique('id')` if dedupe matters.
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_project_path')
            ->withTimestamps();
    }

    public function defaultPath(): ?ProjectPath
    {
        return $this->paths()->where('is_default', true)->first()
            ?? $this->paths()->orderBy('id')->first();
    }
}
