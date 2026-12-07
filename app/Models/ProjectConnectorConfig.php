<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * How GIAM reaches one project's database (Laravel + Spatie projects).
 * The password is write-only: stored encrypted, never serialized.
 */
class ProjectConnectorConfig extends Model
{
    /**
     * Default table / column names of a Laravel + Spatie Permission project.
     */
    public const DEFAULT_SETTINGS = [
        'users_table' => 'users',
        'id_column' => 'id',
        'username_column' => 'username',
        'email_column' => 'email',
        'name_column' => 'name',
        'employee_code_column' => 'employee_code',
        'active_column' => 'is_active',
        'giam_id_column' => 'giam_user_id',
        'identity_source_column' => 'identity_source',
        'roles_table' => 'roles',
        'model_has_roles_table' => 'model_has_roles',
        // null = auto: accept the usual ways Laravel stores the user model in model_has_roles
        // ('App\Models\User', older 'App\User', or a morph-map alias such as 'user').
        'user_model_type' => null,
        'role_guard' => null,
    ];

    protected $fillable = [
        'project_id',
        'driver',
        'db_host',
        'db_port',
        'db_database',
        'db_username',
        'settings',
        'is_enabled',
        'last_tested_at',
        'last_test_status',
        'last_test_error',
        'updated_by',
    ];

    protected $hidden = [
        'db_password_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'is_enabled' => 'boolean',
            'db_port' => 'integer',
            'last_tested_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function setDbPassword(?string $plain): void
    {
        $this->db_password_encrypted = ($plain === null || $plain === '') ? null : Crypt::encryptString($plain);
    }

    public function getDbPassword(): string
    {
        return $this->db_password_encrypted ? Crypt::decryptString($this->db_password_encrypted) : '';
    }

    public function hasPassword(): bool
    {
        return ! empty($this->db_password_encrypted);
    }

    /**
     * Effective table / column names (defaults merged with saved overrides).
     *
     * @return array<string, string|null>
     */
    public function columnMap(): array
    {
        return array_merge(self::DEFAULT_SETTINGS, array_filter((array) $this->settings, fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * Table / column names are used as SQL identifiers, so only plain names are allowed.
     */
    public static function isSafeIdentifier(?string $name): bool
    {
        return $name !== null && (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name);
    }
}
