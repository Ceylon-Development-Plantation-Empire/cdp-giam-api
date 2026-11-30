<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MasterDataDistribution;
use App\Models\MasterDataDistributionTarget;
use App\Models\Project;
use App\Services\Audit\AuditLoggerService;
use App\Services\MasterData\MasterDataDistributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MasterDataDistributionController extends Controller
{
    public function __construct(
        protected MasterDataDistributionService $distributionService,
        protected AuditLoggerService $auditLogger
    ) {}

    /**
     * List registered projects with master-data distribution configuration & eligibility.
     */
    public function projects(Request $request): JsonResponse
    {
        $entity = $request->query('entity_type');

        return response()->json([
            'status' => 'success',
            'data' => $this->distributionService->getProjectRegistryStatus($entity ? (string) $entity : null),
            'supported_entities' => MasterDataDistributionService::SUPPORTED_ENTITIES,
        ]);
    }

    /**
     * Update distribution eligibility and supported entities for a registered project.
     */
    public function updateProjectConfig(int $projectId, Request $request): JsonResponse
    {
        $project = Project::with('integration')->findOrFail($projectId);
        $integration = $project->integration;
        if (! $integration) {
            return response()->json([
                'status' => 'error',
                'message' => 'Project has no integration record configured yet.',
            ], 422);
        }

        $validated = $request->validate([
            'master_data_distribution_enabled' => 'required|boolean',
            'master_data_receive_endpoint' => 'nullable|string|max:255',
            'supported_master_data_entities' => 'nullable|array',
            'supported_master_data_entities.*' => 'string|in:' . implode(',', MasterDataDistributionService::SUPPORTED_ENTITIES),
        ]);

        if ($validated['master_data_distribution_enabled'] && empty(trim((string) $integration->api_base_url))) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot enable distribution: project integration api_base_url is not configured.',
            ], 422);
        }

        $before = [
            'master_data_distribution_enabled' => $integration->master_data_distribution_enabled,
            'master_data_receive_endpoint' => $integration->master_data_receive_endpoint,
            'supported_master_data_entities' => $integration->supported_master_data_entities,
        ];

        $integration->update([
            'master_data_distribution_enabled' => $validated['master_data_distribution_enabled'],
            'master_data_receive_endpoint' => $validated['master_data_receive_endpoint'] ?? $integration->master_data_receive_endpoint ?? '/master-data/receive',
            'supported_master_data_entities' => $validated['supported_master_data_entities'] ?? MasterDataDistributionService::SUPPORTED_ENTITIES,
        ]);

        $this->auditLogger->log(
            action: 'PROJECT_DISTRIBUTION_CONFIG_UPDATED',
            entityType: 'ProjectIntegration',
            entityId: (string) $integration->id,
            beforeData: $before,
            afterData: $validated,
            status: 'SUCCESS',
            actorUserId: $request->user()?->id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Project distribution configuration updated.',
            'data' => collect($this->distributionService->getProjectRegistryStatus())->firstWhere('id', $project->id),
        ]);
    }

    /**
     * List distribution history with per-target statuses.
     */
    public function index(Request $request): JsonResponse
    {
        $query = MasterDataDistribution::with(['targets.project', 'initiator:id,username,name'])
            ->orderByDesc('id');

        if ($request->filled('entity_type')) {
            $query->where('entity_type', (string) $request->input('entity_type'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return response()->json($query->paginate(min((int) $request->input('per_page', 15), 100)));
    }

    /**
     * Get a single distribution and its per-project target statuses.
     */
    public function show(int $id): JsonResponse
    {
        $dist = MasterDataDistribution::with(['targets.project', 'initiator:id,username,name'])
            ->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $dist,
        ]);
    }

    /**
     * List failed / conflict / retry-required deliveries.
     */
    public function failures(): JsonResponse
    {
        $targets = MasterDataDistributionTarget::with(['distribution', 'project'])
            ->whereIn('status', ['FAILED', 'CONFLICT', 'RETRY_REQUIRED'])
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json($targets);
    }

    /**
     * Retry a failed delivery target.
     */
    public function retry(int $targetId, Request $request): JsonResponse
    {
        $target = MasterDataDistributionTarget::with(['distribution', 'project'])->findOrFail($targetId);
        $updated = $this->distributionService->retryTarget($target, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => "Retry queued for {$updated->target_project_code}.",
            'data' => $updated,
        ]);
    }

    /**
     * Get global distribution default settings.
     */
    public function settings(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->distributionService->getSettings(),
        ]);
    }

    /**
     * Update global distribution default settings.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'default_distribution_mode' => 'required|in:none,selected,all',
            'default_project_ids' => 'nullable|array',
            'default_project_ids.*' => 'integer|exists:projects,id',
        ]);

        $settings = $this->distributionService->getSettings();
        $before = $settings->only(['default_distribution_mode', 'default_project_ids']);
        $settings->update([
            'default_distribution_mode' => $validated['default_distribution_mode'],
            'default_project_ids' => $validated['default_project_ids'] ?? [],
            'updated_by' => $request->user()?->id,
        ]);

        $this->auditLogger->log(
            action: 'MASTER_DATA_DISTRIBUTION_SETTINGS_UPDATED',
            entityType: 'MasterDataDistributionSetting',
            entityId: (string) $settings->id,
            beforeData: $before,
            afterData: $validated,
            status: 'SUCCESS',
            actorUserId: $request->user()?->id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Distribution settings updated.',
            'data' => $settings->fresh(),
        ]);
    }
}

