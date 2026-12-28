<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Project\UpdateProjectConnectorRequest;
use App\Models\Project;
use App\Models\ProjectConnectorConfig;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use App\Services\Connectors\ApiProjectConnector;
use App\Services\Connectors\LaravelSpatieConnector;
use App\Services\Connectors\ProjectUserLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Project database connector: read a project's existing users and roles and link them
 * to GIAM users without changing the project's code.
 */
class ProjectConnectorController extends Controller
{
    public function __construct(
        protected ProjectUserLinkService $linkService,
        protected AuditLoggerService $auditLogger
    ) {}

    public function show(Request $request, int|string $projectId): JsonResponse
    {
        $project = $this->project($projectId);
        $config = ProjectConnectorConfig::where('project_id', $project->id)->first();

        return response()->json(['data' => $config ? $this->present($config) : null]);
    }

    public function update(UpdateProjectConnectorRequest $request, int|string $projectId): JsonResponse
    {
        $project = $this->project($projectId);
        $data = $request->validated();

        $config = ProjectConnectorConfig::firstOrNew(['project_id' => $project->id]);
        $before = $config->exists ? $this->present($config) : null;

        // The request has already resolved the driver. Anything else left out keeps its saved value.
        $config->fill(array_intersect_key($data, array_flip(['driver', 'db_host', 'db_database', 'db_username', 'is_enabled'])));
        $config->db_port = $data['db_port'] ?? $config->db_port ?? 3306;
        $config->is_enabled ??= false;
        if (array_key_exists('settings', $data) || ! $config->exists) {
            $config->settings = array_filter((array) ($data['settings'] ?? []), fn ($v) => $v !== null && $v !== '');
        }
        $config->updated_by = $request->user()->id;
        if (! empty($data['db_password'])) {
            $config->setDbPassword($data['db_password']);
        }
        $config->save();

        $this->auditLogger->log(
            action: 'PROJECT_CONNECTOR_UPDATED',
            entityType: 'ProjectConnectorConfig',
            entityId: (string) $config->id,
            beforeData: $before,
            afterData: $this->present($config),
            status: 'SUCCESS',
            projectId: $project->id,
            metadata: ['password_changed' => ! empty($data['db_password'])],
            actorUserId: $request->user()->id
        );

        return response()->json(['data' => $this->present($config)]);
    }

    public function test(Request $request, int|string $projectId): JsonResponse
    {
        $project = $this->project($projectId);
        $config = ProjectConnectorConfig::where('project_id', $project->id)->firstOrFail();

        $result = ($config->driver === 'api' ? new ApiProjectConnector($config) : new LaravelSpatieConnector($config))->testConnection();

        $config->forceFill([
            'last_tested_at' => now(),
            'last_test_status' => $result['ok'] ? 'OK' : 'FAILED',
            'last_test_error' => $result['error'] ?? null,
        ])->save();

        $this->auditLogger->log(
            action: 'PROJECT_CONNECTOR_TESTED',
            entityType: 'ProjectConnectorConfig',
            entityId: (string) $config->id,
            afterData: $result,
            status: $result['ok'] ? 'SUCCESS' : 'FAILED',
            projectId: $project->id,
            actorUserId: $request->user()->id
        );

        return response()->json(['data' => $result], $result['ok'] ? 200 : 422);
    }

    public function users(Request $request, int|string $projectId): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);
        $project = $this->project($projectId);

        return response()->json($this->linkService->preview(
            $project, $data['search'] ?? null, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 50)
        ));
    }

    public function link(Request $request, int|string $projectId): JsonResponse
    {
        $data = $request->validate([
            'local_id' => ['required'],
            'giam_user_id' => ['required', 'integer', 'exists:users,id'],
            'role_id' => ['nullable', 'integer'],
        ]);
        $project = $this->project($projectId);
        $giamUser = User::findOrFail($data['giam_user_id']);

        $access = $this->linkService->link($project, $data['local_id'], $giamUser, $request->user(), $data['role_id'] ?? null);

        return response()->json([
            'message' => 'Project user linked to GIAM.',
            'data' => [
                'access_id' => $access->id,
                'status' => $access->status,
                'role' => $access->roles->first()?->only(['id', 'name']),
            ],
        ]);
    }

    public function unlink(Request $request, int|string $projectId): JsonResponse
    {
        $data = $request->validate(['local_id' => ['required']]);
        $this->linkService->unlink($this->project($projectId), $data['local_id'], $request->user());

        return response()->json(['message' => 'Project user unlinked from GIAM.']);
    }

    public function refreshRoles(Request $request, int|string $projectId): JsonResponse
    {
        $project = $this->project($projectId);

        return response()->json(['data' => $this->linkService->refreshRoles($project, $request->user())]);
    }

    protected function project(int|string $projectId): Project
    {
        return Project::where('id', $projectId)->orWhere('code', $projectId)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(ProjectConnectorConfig $config): array
    {
        return [
            'id' => $config->id,
            'project_id' => $config->project_id,
            'driver' => $config->driver,
            'db_host' => $config->db_host,
            'db_port' => $config->db_port,
            'db_database' => $config->db_database,
            'db_username' => $config->db_username,
            'has_password' => $config->hasPassword(),
            'settings' => $config->columnMap(),
            'is_enabled' => (bool) $config->is_enabled,
            'last_tested_at' => $config->last_tested_at?->toIso8601String(),
            'last_test_status' => $config->last_test_status,
            'last_test_error' => $config->last_test_error,
        ];
    }
}
