<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentTrackerIdentity extends Model
{
    protected $fillable = [
        'agent_id',
        'tracker_config_id',
        'email',
        'api_token',
        'account_id',
    ];

    protected $casts = [
        'api_token' => 'encrypted',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function trackerConfig(): BelongsTo
    {
        return $this->belongsTo(TrackerConfig::class);
    }
}
