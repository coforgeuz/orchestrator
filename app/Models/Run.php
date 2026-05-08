<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Run extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_STOPPED = 'stopped';

    protected $fillable = [
        'issue_key',
        'project_id',
        'status',
        'working_dir',
        'issue_payload',
        'plan',
        'summary',
        'pr_url',
        'pr_urls',
        'stop_requested_at',
    ];

    protected $casts = [
        'issue_payload' => 'array',
        'plan' => 'array',
        'pr_urls' => 'array',
        'stop_requested_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(TaskRun::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AgentMessage::class);
    }
}
