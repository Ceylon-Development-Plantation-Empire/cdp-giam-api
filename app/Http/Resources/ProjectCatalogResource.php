<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectCatalogResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'project_id' => $this->id,
            'project_code' => $this->code,
            'project_name' => $this->name,
            'last_sync_catalog_at' => $this->integration?->last_sync_catalog_at?->toIso8601String(),
            'roles' => $this->roles->map(fn ($r) => [
                'id' => $r->id,
                'external_role_id' => $r->external_role_id,
                'code' => $r->code,
                'name' => $r->name,
                'description' => $r->description,
                'is_active' => (bool) $r->is_active,
            ]),
            'assignable_roles' => $this->roles->where('is_active', true)->map(fn ($r) => [
                'id' => $r->id,
                'external_role_id' => $r->external_role_id,
                'code' => $r->code,
                'name' => $r->name,
                'description' => $r->description,
                'is_active' => true,
            ])->values(),
        ];
    }
}
