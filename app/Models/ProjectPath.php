<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectPath extends Model
{
    protected $fillable = [
        'project_id',
        'path',
        'label',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'bool',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
