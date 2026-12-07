<?php

namespace App\Services\RbacCatalog;

use App\Models\Project;
use App\Models\ProjectRole;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use Illuminate\Support\Facades\DB;

/**
 * Service reconciling a project's ROLE NAMES into GIAM's local catalog.
 * GIAM maps user -> project -> one role; the project owns what each role can do,
 * so modules, permission groups and permissions are not read or stored.
 * Roles missing remotely are deactivated, never deleted (protects existing assignments).
 */
class CatalogSyncHandler
{
    public function __construct(
        protected ProjectRbacDiscoveryService $discoveryService,
        protected AuditLoggerService $auditLogger
    ) {}

    /**
     * Ingest and reconcile remote RBAC definitions into local project catalog.
     *
     * @param Project $project
     * @param User|null $actor
     * @return array<string, int>
     */
    public function sync(Project $project, ?User $actor = null): array
    {
        // 1. Fetch and validate remote access definition outside DB transaction
        $definition = $this->discoveryService->fetchAccessDefinition($project);

        // 2. Perform atomic ingestion inside DB transaction
        return DB::transaction(function () use ($project, $definition, $actor) {
            $stats = [
                'roles_synced' => 0,
            ];

            // Synchronize Roles
            $remoteRoleIds = [];
            foreach ($definition['roles'] as $role) {
                $extId = (string) ($role['id'] ?? $role['code'] ?? null);
                if (! $extId) {
                    continue;
                }
                $remoteRoleIds[] = $extId;
                $code = $role['code'] ?? $extId;

                ProjectRole::updateOrCreate(
                    ['project_id' => $project->id, 'external_role_id' => $extId],
                    [
                        'code' => $code,
                        'name' => $role['name'] ?? $extId,
                        'description' => $role['description'] ?? null,
                        'is_active' => true,
                        'last_synced_at' => now(),
                    ]
                );
                $stats['roles_synced']++;
            }

            // Flag removed roles as inactive (never delete to protect historical assignments)
            ProjectRole::where('project_id', $project->id)
                ->whereNotIn('external_role_id', $remoteRoleIds)
                ->update(['is_active' => false]);

            // Update integration catalog timestamp
            if ($project->integration) {
                $project->integration->update([
                    'last_sync_catalog_at' => now(),
                ]);
            }

            // Audit log
            $this->auditLogger->log(
                action: 'PROJECT_CATALOG_SYNCED',
                entityType: 'Project',
                entityId: $project->code,
                beforeData: null,
                afterData: $stats,
                status: 'SUCCESS',
                projectId: $project->id,
                actorUserId: $actor?->id
            );

            return $stats;
        });
    }
}
