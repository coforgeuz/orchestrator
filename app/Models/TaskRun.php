<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskRun extends Model
{
    public const STATUS_PENDING                = 'pending';
    public const STATUS_RUNNING                = 'running';
    public const STATUS_COMPLETED              = 'completed';
    public const STATUS_FAILED                 = 'failed';
    public const STATUS_BLOCKED                = 'blocked';
    public const STATUS_AWAITING_CLARIFICATION = 'awaiting_clarification';
    public const STATUS_AWAITING_DELEGATION    = 'awaiting_delegation';
    public const STATUS_AWAITING_SIBLING       = 'awaiting_sibling';

    protected $fillable = [
        'run_id',
        'task_id',
        'role',
        'title',
        'description',
        'depends_on',
        'delegated_to_role',
        'delegated_from_task_run_id',
        'delegation_question',
        'wait_on_task_id',
        'parse_retries',
        'status',
        'output',
        'cli_pid',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'depends_on'  => 'array',
        'started_at'  => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    public function delegatedFrom(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class, 'delegated_from_task_run_id');
    }
}
