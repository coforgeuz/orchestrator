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
        // Run-level lifecycle logs (poller pickup, task.pickup before an
        // assignee is resolved) are written before a run_id is known, so
        // we also pull rows whose issue_key matches this run's issue_key
        // — they belong to this run conceptually.
        $issueKey = Run::query()->whereKey($runId)->value('issue_key');

        return $q->where(function (Builder $w) use ($runId, $issueKey): void {
            $w->where('run_id', $runId);
            if ($issueKey !== null && $issueKey !== '') {
                $w->orWhere(function (Builder $i) use ($runId, $issueKey): void {
                    $i->whereNull('run_id')->where('issue_key', $issueKey);
                });
            }
        });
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
        // Filtering by role keeps role-less infrastructure logs (poller
        // pickup, task.pickup before an assignee is resolved) so the run
        // narrative isn't broken — only role-tagged rows from *other* roles
        // are excluded.
        return $role
            ? $q->where(function (Builder $w) use ($role): void {
                $w->where('agent_role', $role)->orWhereNull('agent_role');
            })
            : $q;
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
