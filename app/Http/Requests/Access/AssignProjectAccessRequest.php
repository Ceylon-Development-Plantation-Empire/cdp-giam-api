<?php

namespace App\Http\Requests\Access;

use Illuminate\Foundation\Http\FormRequest;

class AssignProjectAccessRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'project_id' => ['required', 'exists:projects,id'],
            'role_ids' => ['required', 'array', 'size:1'],
            'role_ids.*' => ['integer', 'exists:project_roles,id'],
            'version' => ['nullable', 'integer'], // Required for update, null for new assignment
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'project_id.required' => 'A valid project must be specified for access assignment.',
            'role_ids.required' => 'A project role is required.',
            'role_ids.size' => 'Exactly one project role must be selected.',
            'role_ids.*.exists' => 'One or more selected roles do not exist in the catalog.',
        ];
    }
}
