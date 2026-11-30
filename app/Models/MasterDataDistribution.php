<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasterDataDistribution extends Model
{
    protected $fillable = [
        'uuid',
        'entity_type',
        'source_record_id',
        'record_code',
        'record_name',
        'operation',
        'source_project',
        'initiated_by',
        'payload',
        'payload_version',
        'distribution_mode',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'source_record_id' => 'integer',
            'payload' => 'array',
            'payload_version' => 'integer',
        ];
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(MasterDataDistributionTarget::class, 'distribution_id');
    }
}

