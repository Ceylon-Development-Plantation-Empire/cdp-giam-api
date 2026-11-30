<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MasterDataDistributionSetting extends Model
{
    protected $fillable = [
        'default_distribution_mode',
        'default_project_ids',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'default_project_ids' => 'array',
            'updated_by' => 'integer',
        ];
    }
}

