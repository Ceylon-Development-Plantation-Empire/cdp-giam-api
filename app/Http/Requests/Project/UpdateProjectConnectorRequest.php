<?php

namespace App\Http\Requests\Project;

use App\Models\ProjectConnectorConfig;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectConnectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route already requires PROJECT_CONNECTOR_MANAGE (giam.permission middleware).
        return (bool) $this->user()?->checkPermissionTo('PROJECT_CONNECTOR_MANAGE', 'web');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $identifier = function (string $attribute, mixed $value, \Closure $fail) {
            if ($value !== null && $value !== '' && ! ProjectConnectorConfig::isSafeIdentifier((string) $value)) {
                $fail("The {$attribute} must be a plain table or column name (letters, numbers, underscore).");
            }
        };

        $rules = [
            'driver' => ['sometimes', 'string', 'in:laravel_spatie'],
            'db_host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'db_port' => ['nullable', 'integer', 'between:1,65535'],
            'db_database' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'db_username' => ['required', 'string', 'max:128'],
            // Write-only. Leave empty to keep the stored password.
            'db_password' => ['nullable', 'string', 'max:255'],
            'is_enabled' => ['sometimes', 'boolean'],
            'settings' => ['nullable', 'array:' . implode(',', array_keys(ProjectConnectorConfig::DEFAULT_SETTINGS))],
            'settings.user_model_type' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\\\\]+$/'],
            'settings.role_guard' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
        ];

        foreach (array_keys(ProjectConnectorConfig::DEFAULT_SETTINGS) as $key) {
            if (! in_array($key, ['user_model_type', 'role_guard'], true)) {
                $rules["settings.{$key}"] = ['nullable', 'string', $identifier];
            }
        }

        return $rules;
    }
}
