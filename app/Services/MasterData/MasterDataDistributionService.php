<?php

namespace App\Services\MasterData;

use App\Jobs\DistributeMasterDataTargetJob;
use App\Models\MasterDataDistribution;
use App\Models\MasterDataDistributionSetting;
use App\Models\MasterDataDistributionTarget;
use App\Models\Project;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use App\Services\Integration\ProjectClientFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MasterDataDistributionService
{
    public const SUPPORTED_ENTITIES = [
        'countries',
        'provinces',
        'zonals',
        'regions',
        'groups',
        'branches',
        'departments',
        'designations',
    ];

    public function __construct(
        protected ProjectClientFactory $clientFactory,
        protected AuditLoggerService $auditLogger
    ) {}

    /**
     * Build Vector-compatible payload preserving GIAM numeric ID and parent FK IDs.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(string $entityType, Model $record): array
    {
        $fieldMaps = [
            'countries' => ['description' => 'nullable_raw'],
            'provinces' => ['country_id' => 'nullable_int', 'country_code' => 'nullable_raw'],
            'zonals' => ['province_id' => 'nullable_int', 'province_code' => 'nullable_raw'],
            'regions' => ['zonal_id' => 'nullable_int', 'zonal_code' => 'nullable_raw'],
            'groups' => ['description' => 'nullable_raw'],
            'branches' => [
                'group_id' => 'nullable_int', 'province_id' => 'nullable_int', 'zone_id' => 'nullable_int',
                'region_id' => 'nullable_int', 'region_code' => 'nullable_raw',
                'address_line1' => 'nullable_raw', 'address_line2' => 'nullable_raw', 'city' => 'nullable_raw',
                'postal_code' => 'nullable_raw', 'phone_primary' => 'nullable_raw', 'phone_secondary' => 'nullable_raw',
                'email' => 'nullable_raw', 'fax' => 'nullable_raw', 'opening_date' => 'nullable_string',
                'branch_type' => 'nullable_raw', 'latitude' => 'nullable_float', 'longitude' => 'nullable_float',
                'is_head_office' => 'bool_false',
            ],
            'departments' => ['description' => 'nullable_raw', 'head_id' => 'nullable_int'],
            'designations' => [
                'department_id' => 'nullable_int', 'department_code' => 'nullable_raw',
                'level' => 'nullable_raw', 'order_weight' => 'int_zero', 'description' => 'nullable_raw',
            ],
        ];

        if (! isset($fieldMaps[$entityType])) {
            throw new HttpException(422, "Unsupported master data entity type: {$entityType}");
        }

        $payload = [
            'id' => (int) $record->id,
            'code' => $record->code,
            'name' => $record->name,
        ];

        foreach ($fieldMaps[$entityType] as $field => $cast) {
            $val = $record->{$field};
            $payload[$field] = match ($cast) {
                'nullable_int' => $val !== null ? (int) $val : null,
                'nullable_float' => $val !== null ? (float) $val : null,
                'nullable_string' => $val ? (string) $val : null,
                'int_zero' => (int) ($val ?? 0),
                'bool_false' => (bool) ($val ?? false),
                default => $val ?? null,
            };
        }

        $payload['is_active'] = (bool) ($record->is_active ?? true);

        return $payload;
    }

    /**
     * Return registered projects with their real distribution eligibility (no secrets exposed).
     *
     * @return list<array<string, mixed>>
     */
    public function getProjectRegistryStatus(?string $entityType = null): array
    {
        $projects = Project::with('integration')->orderBy('id')->get();

        return $projects->map(function (Project $project) use ($entityType) {
            $integ = $project->integration;
            $hasUrl = $integ && ! empty(trim((string) $integ->api_base_url));
            $distEnabled = (bool) ($integ?->master_data_distribution_enabled ?? false);
            $supported = $integ?->supported_master_data_entities;
            if (! is_array($supported) || empty($supported)) {
                $supported = self::SUPPORTED_ENTITIES;
            }
            $supportsEntity = $entityType === null || in_array($entityType, $supported, true);
            $eligible = $project->status === 'active' && $hasUrl && $distEnabled && $supportsEntity;

            return [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'project_status' => $project->status,
                'api_base_url_configured' => $hasUrl,
                'api_base_url' => $integ?->api_base_url ?: null,
                'auth_method' => $integ?->auth_method ?? null,
                'verification_status' => $integ?->verification_status ?? 'unverified',
                'master_data_distribution_enabled' => $distEnabled,
                'master_data_receive_endpoint' => $integ?->master_data_receive_endpoint ?: '/master-data/receive',
                'supported_master_data_entities' => $supported,
                'eligible' => $eligible,
                'last_master_data_sync_at' => $integ?->last_master_data_sync_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * Initiate distribution tracking and dispatch background delivery jobs for selected projects.
     * Must be called inside the same DB transaction or immediately after saving the authoritative record.
     *
     * @param list<int> $projectIds
     */
    public function initiateDistribution(
        string $entityType,
        Model $record,
        string $operation,
        ?User $actor,
        string $mode = 'none',
        array $projectIds = []
    ): MasterDataDistribution {
        if (! in_array($entityType, self::SUPPORTED_ENTITIES, true)) {
            throw new HttpException(422, "Unsupported master data entity type: {$entityType}");
        }

        if (! in_array($mode, ['none', 'selected', 'all'], true)) {
            throw new HttpException(422, "Invalid distribution mode: {$mode}");
        }

        $payload = $this->buildPayload($entityType, $record);
        $previousMaxVersion = (int) MasterDataDistribution::where('entity_type', $entityType)
            ->where('source_record_id', $record->id)
            ->max('payload_version');
        $payloadVersion = $operation === 'create' && $previousMaxVersion === 0 ? 1 : $previousMaxVersion + 1;

        $targetProjects = $this->resolveTargetProjects($entityType, $mode, $projectIds);
        $initialStatus = ($mode === 'none' || $targetProjects->isEmpty()) ? 'GIAM_ONLY' : 'PENDING';

        $distribution = MasterDataDistribution::create([
            'uuid' => (string) Str::uuid(),
            'entity_type' => $entityType,
            'source_record_id' => (int) $record->id,
            'record_code' => (string) ($record->code ?? ''),
            'record_name' => (string) ($record->name ?? ''),
            'operation' => $operation,
            'source_project' => 'giam',
            'initiated_by' => $actor?->id,
            'payload' => $payload,
            'payload_version' => $payloadVersion,
            'distribution_mode' => $mode,
            'status' => $initialStatus,
        ]);

        foreach ($targetProjects as $project) {
            $target = MasterDataDistributionTarget::create([
                'distribution_id' => $distribution->id,
                'project_id' => $project->id,
                'target_project_code' => $project->code,
                'idempotency_key' => (string) Str::uuid(),
                'status' => 'PENDING',
                'attempts' => 0,
                'attempt_history' => [],
            ]);

            DistributeMasterDataTargetJob::dispatch($target->id)
                ->onConnection('database_imports')
                ->onQueue('imports')
                ->afterCommit();
        }

        $this->auditLogger->log(
            action: 'MASTER_DATA_DISTRIBUTION_INITIATED',
            entityType: 'MasterDataDistribution',
            entityId: (string) $distribution->id,
            beforeData: null,
            afterData: [
                'entity_type' => $entityType,
                'source_record_id' => $record->id,
                'operation' => $operation,
                'mode' => $mode,
                'payload_version' => $payloadVersion,
                'targets' => $targetProjects->pluck('code')->all(),
            ],
            status: 'SUCCESS',
            actorUserId: $actor?->id
        );

        return $distribution->load('targets');
    }

    /**
     * Resolve and validate eligible target projects.
     *
     * @param list<int> $projectIds
     * @return \Illuminate\Support\Collection<int, Project>
     */
    protected function resolveTargetProjects(string $entityType, string $mode, array $projectIds)
    {
        if ($mode === 'none') {
            return collect();
        }

        $projects = Project::with('integration')->orderBy('id')->get();
        $eligible = $projects->filter(function (Project $p) use ($entityType) {
            $integ = $p->integration;
            if (! $integ || $p->status !== 'active') {
                return false;
            }
            if (empty(trim((string) $integ->api_base_url)) || ! $integ->master_data_distribution_enabled) {
                return false;
            }
            $supported = $integ->supported_master_data_entities;
            if (is_array($supported) && ! empty($supported) && ! in_array($entityType, $supported, true)) {
                return false;
            }

            return true;
        });

        if ($mode === 'all') {
            return $eligible->values();
        }

        $requestedIds = array_values(array_unique(array_map('intval', $projectIds)));
        if (empty($requestedIds)) {
            throw new HttpException(422, 'Select at least one eligible project when distribution mode is "selected".');
        }

        $eligibleById = $eligible->keyBy('id');
        $selected = collect();
        foreach ($requestedIds as $pid) {
            if (! $eligibleById->has($pid)) {
                $proj = $projects->firstWhere('id', $pid);
                $label = $proj ? "{$proj->name} ({$proj->code})" : "ID {$pid}";
                throw new HttpException(422, "Project {$label} is not configured or eligible for '{$entityType}' distribution.");
            }
            $selected->push($eligibleById->get($pid));
        }

        return $selected;
    }

    /**
     * Deliver a single MasterDataDistributionTarget to its destination project API.
     */
    public function deliverTarget(MasterDataDistributionTarget $target): void
    {
        $target->loadMissing(['distribution', 'project.integration']);
        $distribution = $target->distribution;
        $project = $target->project;
        $integration = $project?->integration;

        if (! $distribution || ! $project || ! $integration || empty(trim((string) $integration->api_base_url))) {
            $this->recordTargetFailure($target, 'FAILED', null, 'Project integration endpoint is missing or disabled.');
            $this->refreshDistributionStatus($distribution);

            return;
        }

        $claimed = MasterDataDistributionTarget::whereKey($target->id)
            ->whereIn('status', ['PENDING', 'RETRY_REQUIRED'])
            ->update([
                'status' => 'PROCESSING',
                'attempts' => DB::raw('attempts + 1'),
                'last_attempt_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $target->refresh();

        $endpoint = ltrim((string) ($integration->master_data_receive_endpoint ?: '/master-data/receive'), '/');
        $requestBody = [
            'entity_type' => $distribution->entity_type,
            'operation' => $distribution->operation,
            'source_project' => $distribution->source_project,
            'payload_version' => $distribution->payload_version,
            'idempotency_key' => $target->idempotency_key,
            'record' => $distribution->payload,
        ];

        try {
            $client = $this->clientFactory->make($project, 10);
            $response = $client->withHeaders([
                'X-GIAM-Idempotency-Key' => $target->idempotency_key,
            ])->post($endpoint, $requestBody);

            $statusCode = $response->status();
            $json = $response->json() ?? [];

            if ($response->successful()) {
                $respStatus = strtolower((string) ($json['status'] ?? 'distributed'));
                $finalStatus = $respStatus === 'already_synchronized' ? 'ALREADY_SYNCHRONIZED' : 'DISTRIBUTED';

                $history = $target->attempt_history ?? [];
                $history[] = [
                    'attempt' => $target->attempts,
                    'timestamp' => now()->toIso8601String(),
                    'http_status' => $statusCode,
                    'outcome' => $finalStatus,
                    'message' => $json['message'] ?? 'Delivered successfully.',
                ];

                $target->update([
                    'status' => $finalStatus,
                    'response_code' => $statusCode,
                    'error_message' => null,
                    'completed_at' => now(),
                    'attempt_history' => $history,
                ]);

                $integration->update(['last_master_data_sync_at' => now()]);
                $this->refreshDistributionStatus($distribution);

                return;
            }

            $errorMessage = (string) ($json['message'] ?? $response->body() ?: "HTTP {$statusCode}");
            $targetStatus = match (true) {
                $statusCode === 409 => 'CONFLICT',
                $statusCode === 422 || $statusCode === 400 || $statusCode === 401 || $statusCode === 403 => 'FAILED',
                default => 'RETRY_REQUIRED',
            };

            $this->recordTargetFailure($target, $targetStatus, $statusCode, $errorMessage);
            $this->refreshDistributionStatus($distribution);

            if ($targetStatus === 'RETRY_REQUIRED') {
                throw new \RuntimeException("Transient delivery failure to {$project->code} (HTTP {$statusCode}): {$errorMessage}");
            }
        } catch (\Throwable $e) {
            if ($target->fresh()->status === 'PROCESSING') {
                $this->recordTargetFailure($target, 'RETRY_REQUIRED', null, $e->getMessage());
                $this->refreshDistributionStatus($distribution);
            }
            Log::warning("Master data distribution failed for target [{$target->id}] ({$project->code}): {$e->getMessage()}");
            throw $e;
        }
    }

    protected function recordTargetFailure(
        MasterDataDistributionTarget $target,
        string $status,
        ?int $httpStatus,
        string $message
    ): void {
        $history = $target->attempt_history ?? [];
        $history[] = [
            'attempt' => $target->attempts,
            'timestamp' => now()->toIso8601String(),
            'http_status' => $httpStatus,
            'outcome' => $status,
            'message' => $message,
        ];

        $target->update([
            'status' => $status,
            'response_code' => $httpStatus,
            'error_message' => $message,
            'attempt_history' => $history,
        ]);
    }

    public function refreshDistributionStatus(?MasterDataDistribution $distribution): void
    {
        if (! $distribution) {
            return;
        }

        $targets = $distribution->targets()->get();
        if ($targets->isEmpty()) {
            $distribution->update(['status' => 'GIAM_ONLY']);

            return;
        }

        $statuses = $targets->pluck('status')->all();
        $allSuccess = collect($statuses)->every(fn ($s) => in_array($s, ['DISTRIBUTED', 'ALREADY_SYNCHRONIZED'], true));
        $anyPending = collect($statuses)->contains(fn ($s) => in_array($s, ['PENDING', 'PROCESSING'], true));
        $anySuccess = collect($statuses)->contains(fn ($s) => in_array($s, ['DISTRIBUTED', 'ALREADY_SYNCHRONIZED'], true));

        $overall = match (true) {
            $allSuccess => 'COMPLETED',
            $anyPending => 'PROCESSING',
            $anySuccess => 'PARTIAL_FAILURE',
            default => 'FAILED',
        };

        $distribution->update(['status' => $overall]);
    }

    /**
     * Retry a failed or retry-required target delivery without duplicating records.
     */
    public function retryTarget(MasterDataDistributionTarget $target, ?User $actor): MasterDataDistributionTarget
    {
        if (in_array($target->status, ['DISTRIBUTED', 'ALREADY_SYNCHRONIZED'], true)) {
            throw new HttpException(422, 'Target delivery is already synchronized.');
        }

        DB::transaction(function () use ($target, $actor) {
            $target->update([
                'status' => 'PENDING',
                'error_message' => null,
            ]);
            $target->distribution?->update(['status' => 'PROCESSING']);

            DistributeMasterDataTargetJob::dispatch($target->id)
                ->onConnection('database_imports')
                ->onQueue('imports')
                ->afterCommit();

            $this->auditLogger->log(
                action: 'MASTER_DATA_DISTRIBUTION_RETRIED',
                entityType: 'MasterDataDistributionTarget',
                entityId: (string) $target->id,
                beforeData: null,
                afterData: [
                    'distribution_id' => $target->distribution_id,
                    'target_project' => $target->target_project_code,
                    'idempotency_key' => $target->idempotency_key,
                ],
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );
        });

        return $target->fresh(['distribution', 'project']);
    }

    public function getSettings(): MasterDataDistributionSetting
    {
        return MasterDataDistributionSetting::firstOrCreate([], [
            'default_distribution_mode' => 'none',
            'default_project_ids' => [],
        ]);
    }
}

