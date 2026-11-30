<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MasterDataDistributionTarget extends Model
{
    protected $fillable = [
        'distribution_id',
        'project_id',
        'target_project_code',
        'idempotency_key',
        'status',
        'attempts',
        'response_code',
        'error_message',
        'last_attempt_at',
        'completed_at',
        'attempt_history',
    ];

    protected function casts(): array
    {
        return [
            'distribution_id' => 'integer',
            'project_id' => 'integer',
            'attempts' => 'integer',
            'response_code' => 'integer',
            'last_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
            'attempt_history' => 'array',
        ];
    }

    public function distribution(): BelongsTo
    {
        return $this->belongsTo(MasterDataDistribution::class, 'distribution_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}

