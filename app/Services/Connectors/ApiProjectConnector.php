<?php

namespace App\Services\Connectors;

use App\Models\Project;
use App\Models\ProjectConnectorConfig;
use App\Services\Integration\ProjectClientFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Reads a project's existing users and roles through the project's own GIAM integration API
 * (the same base URL and secret GIAM already uses for provisioning) and links one of them
 * to a GIAM user. No database access to the project is needed.
 *
 * Project routes (under the integration api_base_url):
 *   GET  users?search=&page=&per_page=   one page of users with roles, plus meta
 *   GET  users/{localId}           one user
 *   POST users/{localId}/link      {giam_user_id} or {giam_user_id, verification: auto, identity}
 *   POST users/{localId}/unlink    {giam_user_id}
 */
class ApiProjectConnector implements ProjectConnector
{
    public function __construct(
        private ProjectConnectorConfig $config,
        private ?ProjectClientFactory $factory = null
    ) {
        $this->factory ??= app(ProjectClientFactory::class);
    }

    protected function project(): Project
    {
        return $this->config->project ?? Project::findOrFail($this->config->project_id);
    }

    protected function client(): PendingRequest
    {
        $project = $this->project();
        if (! $project->integration) {
            throw new HttpException(422, "Project [{$project->code}] has no integration (API URL and secret) configured.");
        }

        return $this->factory->make($project, 15);
    }

    public function testConnection(): array
    {
        try {
            $response = $this->client()->get('users', ['limit' => 1, 'per_page' => 1]);
            if (! $response->successful()) {
                return ['ok' => false, 'error' => $this->failure($response)];
            }
            if (! is_array($response->json('data'))) {
                return ['ok' => false, 'error' => 'The project answered but not with a {"data": [...]} users list. Check the API base URL and that the project has the users routes.'];
            }

            return ['ok' => true, 'users' => (int) ($response->json('meta.total') ?? count($response->json('data')))];
        } catch (HttpException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    public function listPage(?string $search = null, int $page = 1, int $perPage = 50): array
    {
        $page = max(1, $page);
        $perPage = max(1, min($perPage, 200));
        $query = ['page' => $page, 'per_page' => $perPage, 'limit' => $perPage];
        if ($search !== null && trim($search) !== '') {
            $query['search'] = trim($search);
        }

        $response = $this->client()->get('users', $query);
        if (! $response->successful()) {
            throw new HttpException(502, 'Project users request failed: ' . $this->failure($response));
        }
        $batch = $response->json('data');
        if (! is_array($batch)) {
            throw new HttpException(502, 'Project users response is not a {"data": [...]} list.');
        }

        $meta = $response->json('meta');
        if (isset($meta['last_page'])) {
            $total = (int) ($meta['total'] ?? count($batch));
            $lastPage = (int) $meta['last_page'];
            $perPage = (int) ($meta['per_page'] ?? $perPage);
        } else {
            // A project without paging returns everything at once: page it here, drop nothing.
            $total = count($batch);
            $lastPage = max(1, (int) ceil($total / $perPage));
            $batch = array_slice($batch, ($page - 1) * $perPage, $perPage);
        }

        return [
            'data' => array_map(fn ($item) => $this->normalize((array) $item), array_values($batch)),
            'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage],
        ];
    }

    public function allUsers(?string $search = null): iterable
    {
        $page = 1;
        do {
            $result = $this->listPage($search, $page, 200);
            foreach ($result['data'] as $row) {
                yield $row;
            }
        } while ($result['data'] !== [] && $page++ < $result['meta']['last_page']);
    }

    public function findUser(int|string $localId): ?array
    {
        $response = $this->client()->get('users/' . rawurlencode((string) $localId));
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new HttpException(502, 'Project user request failed: ' . $this->failure($response));
        }

        return $this->normalize((array) ($response->json('data') ?? []));
    }

    public function linkUser(int|string $localId, int $giamUserId, ?array $identity = null): void
    {
        $this->write('link', $localId, ['giam_user_id' => $giamUserId]
            + ($identity === null ? [] : ['verification' => 'auto', 'identity' => $identity]));
    }

    public function unlinkUser(int|string $localId, int $giamUserId): void
    {
        $this->write('unlink', $localId, ['giam_user_id' => $giamUserId]);
    }

    /** @param array<string, mixed> $body */
    protected function write(string $action, int|string $localId, array $body): void
    {
        $response = $this->client()->post('users/' . rawurlencode((string) $localId) . '/' . $action, $body);
        if ($response->successful()) {
            return;
        }
        // Pass the project's own verdict through: 404 not found, 409 already linked.
        $status = in_array($response->status(), [404, 409, 422], true) ? $response->status() : 502;
        throw new HttpException($status, $this->failure($response));
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    protected function normalize(array $r): array
    {
        $roles = [];
        foreach ((array) ($r['roles'] ?? []) as $role) {
            if (is_array($role) && isset($role['id'])) {
                $roles[] = ['id' => (string) $role['id'], 'name' => (string) ($role['name'] ?? $role['id'])];
            }
        }
        // Flat form (role_ids + role_names) is what the guide tells projects to return.
        if ($roles === [] && ! empty($r['role_ids'])) {
            $names = array_values((array) ($r['role_names'] ?? []));
            foreach (array_values((array) $r['role_ids']) as $i => $id) {
                $roles[] = ['id' => (string) $id, 'name' => (string) ($names[$i] ?? $id)];
            }
        }
        $giamId = $r['giam_user_id'] ?? null;

        return [
            'local_id' => $r['id'] ?? $r['local_id'] ?? null,
            'username' => $r['username'] ?? null,
            'email' => $r['email'] ?? null,
            'name' => $r['name'] ?? null,
            'employee_code' => $r['employee_code'] ?? null,
            'is_active' => array_key_exists('is_active', $r) ? (bool) $r['is_active'] : true,
            'giam_user_id' => ($giamId === null || $giamId === '') ? null : (int) $giamId,
            'role_ids' => array_column($roles, 'id'),
            'role_names' => array_column($roles, 'name'),
        ];
    }

    protected function failure(Response $response): string
    {
        $message = $response->json('message');
        $text = is_string($message) && $message !== '' ? $message : 'HTTP ' . $response->status();

        return mb_substr('HTTP ' . $response->status() . ': ' . $text, 0, 300);
    }
}
