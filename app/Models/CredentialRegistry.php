<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Model representing central enterprise credential reservations.
 * Enforces canonical uniqueness across principal accounts.
 */
class CredentialRegistry extends Model
{
    protected $table = 'credential_registry';

    public $timestamps = false;

    protected $fillable = [
        'credential_type',
        'identifier_normalized',
        'principal_type',
        'principal_id',
        'is_username',
        'is_email',
        'reserved_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_username' => 'boolean',
            'is_email' => 'boolean',
            'reserved_at' => 'datetime',
        ];
    }

    /**
     * Scope to find a reservation by normalized identifier.
     */
    public function scopeFindByIdentifier($query, string $normalizedValue)
    {
        return $query->where('identifier_normalized', $normalizedValue);
    }

    /**
     * Scope to find a reservation by normalized identifier and type.
     */
    public function scopeFindByNormalized($query, string $type, string $normalizedValue)
    {
        return $query->where('identifier_normalized', $normalizedValue)
                     ->where(function ($q) use ($type) {
                         if ($type === 'username') {
                             $q->where('is_username', true)->orWhere('credential_type', 'username');
                         } elseif ($type === 'email') {
                             $q->where('is_email', true)->orWhere('credential_type', 'email');
                         } else {
                             $q->where('credential_type', $type);
                         }
                     });
    }
}
