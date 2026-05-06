<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'run_id',
        'project_id',
        'task_run_id',
        'agent_id',
        'agent_role',
        'issue_key',
        'action',
        'level',
        'message',
        'context',
    ];

    protected $casts = [
        'context'    => 'array',
        'created_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function taskRun(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function scopeForRun(Builder $q, int $runId): Builder
    {
        return $q->where('run_id', $runId);
    }

    public function scopeForProject(Builder $q, ?int $projectId): Builder
    {
        return $projectId ? $q->where('project_id', $projectId) : $q;
    }

    public function scopeForTaskRun(Builder $q, int $taskRunId): Builder
    {
        return $q->where('task_run_id', $taskRunId);
    }

    public function scopeForRole(Builder $q, ?string $role): Builder
    {
        return $role ? $q->where('agent_role', $role) : $q;
    }

    public function scopeForLevel(Builder $q, ?string $level): Builder
    {
        return $level ? $q->where('level', $level) : $q;
    }

    public function scopeForAction(Builder $q, ?string $action): Builder
    {
        return $action ? $q->where('action', $action) : $q;
    }
}
