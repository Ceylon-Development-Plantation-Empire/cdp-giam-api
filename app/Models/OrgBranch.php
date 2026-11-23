<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrgBranch extends Model
{
    use HasFactory;

    protected $table = 'org_branches';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'group_id',
        'province_id',
        'zone_id',
        'region_id',
        'region_code',
        'code',
        'name',
        'city',
        'address_line1',
        'address_line2',
        'postal_code',
        'phone_primary',
        'phone_secondary',
        'email',
        'fax',
        'opening_date',
        'branch_type',
        'latitude',
        'longitude',
        'is_head_office',
        'is_active',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'group_id' => 'integer',
            'province_id' => 'integer',
            'zone_id' => 'integer',
            'region_id' => 'integer',
            'opening_date' => 'date',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_head_office' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Get the parent group for this branch.
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(OrgGroup::class, 'group_id', 'id');
    }

    /**
     * Get the parent region for this branch.
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(OrgRegion::class, 'region_code', 'code');
    }

    /**
     * Get the employees assigned to this branch.
     */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'branch_code', 'code');
    }
}
