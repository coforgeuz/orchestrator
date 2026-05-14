<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ProjectPath extends Model
{
    protected $fillable = [
        'project_id',
        'path',
        'label',
        'base_branch',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'bool',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_project_path')
            ->withPivot('project_id')
            ->withTimestamps();
    }
}
