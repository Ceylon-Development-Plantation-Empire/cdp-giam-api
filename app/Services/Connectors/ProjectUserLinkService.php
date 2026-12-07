<?php

namespace App\Services\Connectors;

use App\Models\Project;
use App\Models\ProjectConnectorConfig;
use App\Models\ProjectRole;
use App\Models\User;
use App\Models\UserProjectAccess;
use App\Services\Audit\AuditLoggerService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Links users who already exist in a project to their GIAM user.
 * The project is the source of truth for the role: GIAM reads it and stores it.
 */
class ProjectUserLinkService
{
    public function __construct(
        protected AuditLoggerService $auditLogger
    ) {}

    public function connectorFor(Project $project, bool $requireEnabled = true): LaravelSpatieConnector
    {
        $config = ProjectConnectorConfig::where('project_id', $project->id)->first();
        if (! $config || ($requireEnabled && ! $config->is_enabled)) {
            throw new HttpException(422, "No enabled database connector for project [{$project->code}].");
        }

        return new LaravelSpatieConnector($config);
    }

    /**
     * Project users with a suggested GIAM match (employee code, then email, then username)
     * and the GIAM project role their project role maps to.
     *
     * @return array<int, array<string, mixed>>
     */
    public function preview(Project $project, ?string $search = null): array
    {
        $rows = $this->connectorFor($project)->listUsers($search);
        $roles = ProjectRole::where('project_id', $project->id)->get();

        // Two queries for the whole list instead of several per project user
        $index = $this->giamUserIndex($rows);
        $statusByUser = UserProjectAccess::where('project_id', $project->id)
            ->whereIn('user_id', $index['id']->keys())
            ->pluck('status', 'user_id');

        return array_map(function (array $row) use ($roles, $index, $statusByUser) {
            [$match, $matchedBy] = $this->findGiamMatch($row, $index);
            $mapped = $this->mapRoles($row, $roles);
            $linkedUser = $row['giam_user_id'] ? $index['id']->get((int) $row['giam_user_id']) : null;

            return array_merge($row, [
                'linked_giam_user' => $linkedUser ? $this->userSummary($linkedUser) : null,
                'suggested_giam_user' => $match ? $this->userSummary($match) : null,
                'matched_by' => $matchedBy,
                'giam_roles' => $mapped->map(fn (ProjectRole $r) => ['id' => $r->id, 'name' => $r->name])->values()->all(),
                'giam_access_status' => $match ? ($statusByUser[$match->id] ?? null) : null,
            ]);
        }, $rows);
    }

    /**
     * Link one project user to one GIAM user and store the project's role in GIAM.
     */
    public function link(Project $project, int|string $localId, User $giamUser, User $actor, ?int $roleId = null): UserProjectAccess
    {
        $connector = $this->connectorFor($project);
        $row = $connector->findUser($localId);
        if (! $row) {
            throw new HttpException(404, 'Project user not found.');
        }

        $mapped = $this->mapRoles($row, ProjectRole::where('project_id', $project->id)->get());
        if ($mapped->isEmpty()) {
            throw new HttpException(422, empty($row['role_ids'])
                ? 'This project user has no role in the project. Give them a role there first.'
                : 'Their project role is not in GIAM yet. Sync the project roles first.');
        }
        if ($mapped->count() > 1) {
            $role = $roleId ? $mapped->firstWhere('id', $roleId) : null;
            if (! $role) {
                throw new HttpException(422, 'This project user has more than one role. Choose the one GIAM should keep.');
            }
        } else {
            $role = $mapped->first();
        }
        if (! $role->is_active) {
            throw new HttpException(422, "Role [{$role->name}] is inactive in GIAM.");
        }

        $existing = UserProjectAccess::where('user_id', $giamUser->id)->where('project_id', $project->id)->first();
        $before = $existing?->load('roles')->toArray();

        $access = DB::transaction(function () use ($connector, $localId, $giamUser, $project, $role, $actor, $existing) {
            $access = $existing ?? new UserProjectAccess([
                'user_id' => $giamUser->id,
                'project_id' => $project->id,
            ]);
            $access->status = 'ACTIVE';
            $access->assigned_by = $actor->id;
            $access->assigned_at = $access->assigned_at ?? now();
            $access->revoked_by = null;
            $access->revoked_at = null;
            $access->revocation_reason = null;
            $access->save();

            // One role per access: the role read from the project.
            $access->roles()->sync([$role->id => ['external_role_id' => $role->external_role_id]]);

            // Last step: write giam_user_id into the project. If it fails, GIAM rolls back too.
            $connector->linkUser($localId, $giamUser->id);

            return $access;
        });

        $this->auditLogger->log(
            action: 'PROJECT_USER_LINKED',
            entityType: 'UserProjectAccess',
            entityId: (string) $access->id,
            beforeData: $before,
            afterData: $access->fresh('roles')->toArray(),
            status: 'SUCCESS',
            projectId: $project->id,
            metadata: ['project_local_user_id' => (string) $localId, 'project_role' => $role->name],
            actorUserId: $actor->id
        );

        return $access->fresh('roles');
    }

    /**
     * Undo a link: clear giam_user_id on the project user and mark that person's GIAM access
     * to the project REVOKED. Nothing is sent to the project; the admin can link the right person.
     */
    public function unlink(Project $project, int|string $localId, User $actor): void
    {
        $connector = $this->connectorFor($project);
        $row = $connector->findUser($localId);
        if (! $row) {
            throw new HttpException(404, 'Project user not found.');
        }
        if ($row['giam_user_id'] === null) {
            throw new HttpException(422, 'This project user is not linked.');
        }
        $giamUserId = $row['giam_user_id'];

        $access = UserProjectAccess::where('user_id', $giamUserId)->where('project_id', $project->id)->first();
        $before = $access?->load('roles')->toArray();

        DB::transaction(function () use ($connector, $localId, $giamUserId, $access, $actor) {
            if ($access && $access->status !== 'REVOKED') {
                $access->status = 'REVOKED';
                $access->revoked_by = $actor->id;
                $access->revoked_at = now();
                $access->revocation_reason = "Unlinked from project user [{$localId}].";
                $access->save();
            }

            // Last step: clear the project row. If it fails, GIAM rolls back too.
            $connector->unlinkUser($localId, $giamUserId);
        });

        $this->auditLogger->log(
            action: 'PROJECT_USER_UNLINKED',
            entityType: 'UserProjectAccess',
            entityId: (string) ($access?->id ?? $giamUserId),
            beforeData: $before,
            afterData: $access?->fresh()?->toArray(),
            status: 'SUCCESS',
            projectId: $project->id,
            metadata: ['project_local_user_id' => (string) $localId, 'giam_user_id' => $giamUserId],
            actorUserId: $actor->id
        );
    }

    /**
     * Re-read the role of every linked project user and store it in GIAM when it changed
     * in the project. Never grants new access: revoked or missing GIAM access is skipped.
     *
     * @return array{updated: int, unchanged: int, skipped: array<int, array{local_id: mixed, username: ?string, reason: string}>}
     */
    public function refreshRoles(Project $project, User $actor): array
    {
        $roles = ProjectRole::where('project_id', $project->id)->get();
        $result = ['updated' => 0, 'unchanged' => 0, 'skipped' => []];
        $skip = function (array $row, string $reason) use (&$result) {
            $result['skipped'][] = ['local_id' => $row['local_id'], 'username' => $row['username'], 'reason' => $reason];
        };

        foreach ($this->connectorFor($project)->listUsers(null, 2000) as $row) {
            if ($row['giam_user_id'] === null) {
                continue;
            }
            $access = UserProjectAccess::with('roles')
                ->where('user_id', $row['giam_user_id'])->where('project_id', $project->id)->first();
            if (! $access || $access->status === 'REVOKED') {
                $skip($row, 'No active GIAM access for this project.');
                continue;
            }

            $mapped = $this->mapRoles($row, $roles);
            if ($mapped->isEmpty()) {
                $skip($row, empty($row['role_ids']) ? 'No role in the project.' : 'Project role is not in GIAM. Sync roles first.');
                continue;
            }

            $currentIds = $access->roles->pluck('id')->all();
            if (count($currentIds) === 1 && $mapped->contains('id', $currentIds[0])) {
                $result['unchanged']++;
                continue;
            }
            if ($mapped->count() > 1) {
                $skip($row, 'More than one role in the project. Choose one with Link.');
                continue;
            }

            $role = $mapped->first();
            $before = $access->toArray();
            $access->roles()->sync([$role->id => ['external_role_id' => $role->external_role_id]]);
            $result['updated']++;

            $this->auditLogger->log(
                action: 'PROJECT_ROLE_REFRESHED',
                entityType: 'UserProjectAccess',
                entityId: (string) $access->id,
                beforeData: $before,
                afterData: $access->fresh('roles')->toArray(),
                status: 'SUCCESS',
                projectId: $project->id,
                metadata: ['project_local_user_id' => (string) $row['local_id'], 'project_role' => $role->name],
                actorUserId: $actor->id
            );
        }

        $this->auditLogger->log(
            action: 'PROJECT_ROLES_REFRESHED',
            entityType: 'Project',
            entityId: (string) $project->id,
            afterData: ['updated' => $result['updated'], 'unchanged' => $result['unchanged'], 'skipped' => count($result['skipped'])],
            status: 'SUCCESS',
            projectId: $project->id,
            actorUserId: $actor->id
        );

        return $result;
    }

    /**
     * Find the project user matching a GIAM user (for automatic linking on 409).
     *
     * @return array<string, mixed>|null
     */
    public function findProjectUserFor(Project $project, User $user): ?array
    {
        $connector = $this->connectorFor($project);
        foreach ([$user->employee_code, $user->email, $user->username] as $term) {
            if (! $term) {
                continue;
            }
            foreach ($connector->listUsers($term, 20) as $row) {
                if ($row['giam_user_id'] !== null && $row['giam_user_id'] !== $user->id) {
                    continue;
                }
                if (($user->employee_code && strcasecmp((string) $row['employee_code'], $user->employee_code) === 0)
                    || ($user->email && strcasecmp((string) $row['email'], $user->email) === 0)
                    || strcasecmp((string) $row['username'], $user->username) === 0) {
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: ?User, 1: ?string}
     */
    /**
     * GIAM users that any of these project rows could match, keyed for lookup without further queries.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, \Illuminate\Support\Collection<string|int, User>>
     */
    protected function giamUserIndex(array $rows): array
    {
        $values = fn (string $key) => array_values(array_unique(array_filter(array_column($rows, $key))));
        $users = User::query()
            ->whereIn('id', $values('giam_user_id'))
            ->orWhereIn('employee_code', $values('employee_code'))
            ->orWhereIn('email', $values('email'))
            ->orWhereIn('username', $values('username'))
            ->get();
        // MySQL compares these case-insensitively, so the lookup keys do too
        $by = fn (string $col) => $users->filter(fn (User $u) => $u->{$col} !== null)
            ->keyBy(fn (User $u) => strtolower((string) $u->{$col}));

        return [
            'id' => $users->keyBy('id'),
            'employee_code' => $by('employee_code'),
            'email' => $by('email'),
            'username' => $by('username'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, \Illuminate\Support\Collection<string|int, User>> $index
     */
    protected function findGiamMatch(array $row, array $index): array
    {
        if ($row['giam_user_id']) {
            return [$index['id']->get((int) $row['giam_user_id']), 'linked'];
        }
        foreach (['employee_code', 'email', 'username'] as $field) {
            if (! empty($row[$field]) && ($u = $index[$field]->get(strtolower((string) $row[$field])))) {
                return [$u, $field];
            }
        }

        return [null, null];
    }

    /**
     * Project role ids mapped to active GIAM project_roles by external_role_id only.
     * Names are never used: two projects (or a renamed role) can share a name with a different meaning.
     *
     * @param array<string, mixed> $row
     * @param \Illuminate\Support\Collection<int, ProjectRole> $roles
     * @return \Illuminate\Support\Collection<int, ProjectRole>
     */
    protected function mapRoles(array $row, $roles)
    {
        $byExternalId = $roles->filter(fn (ProjectRole $r) => $r->is_active)
            ->keyBy(fn (ProjectRole $r) => (string) $r->external_role_id);

        return collect($row['role_ids'])
            ->map(fn ($rid) => $byExternalId->get((string) $rid))
            ->filter()->unique('id')->values();
    }

    /**
     * @return array<string, mixed>
     */
    protected function userSummary(User $u): array
    {
        return ['id' => $u->id, 'username' => $u->username, 'name' => $u->name, 'employee_code' => $u->employee_code, 'email' => $u->email];
    }
}
