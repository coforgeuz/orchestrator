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

    protected $fillable = [
        'run_id',
        'task_id',
        'role',
        'title',
        'description',
        'depends_on',
        'status',
        'output',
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
}
