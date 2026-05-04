<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeenTask extends Model
{
    protected $fillable = [
        'tracker',
        'task_id',
        'change_fingerprint',
    ];
}
