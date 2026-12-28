<?php

namespace App\Services\Connectors;

use App\Models\ProjectConnectorConfig;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Reads users and roles from a Laravel + Spatie Permission project's database and links
 * an existing project user to a GIAM user. Project code is not touched.
 *
 * The only write is linkUser(): it sets giam_user_id (and identity_source = 'giam_linked'
 * when that column exists) on one row of the project's users table.
 */
class LaravelSpatieConnector implements ProjectConnector
{
    /** @var array<string, string|null> */
    private array $map;

    /** @var array<int, string>|null */
    private ?array $userColumns = null;

    private ?Connection $connection = null;

    public function __construct(private ProjectConnectorConfig $config)
    {
        $this->map = $config->columnMap();

        foreach (['users_table', 'id_column', 'roles_table', 'model_has_roles_table'] as $key) {
            if (! ProjectConnectorConfig::isSafeIdentifier($this->map[$key])) {
                throw new HttpException(422, "Connector setting [{$key}] is not a valid table/column name.");
            }
        }
    }

    public function connectionName(): string
    {
        return 'connector_project_' . $this->config->project_id;
    }

    protected function db(): Connection
    {
        if ($this->connection) {
            return $this->connection;
        }
        $name = $this->connectionName();
        config(["database.connections.{$name}" => [
            'driver' => 'mysql',
            'host' => $this->config->db_host,
            'port' => $this->config->db_port ?: 3306,
            'database' => $this->config->db_database,
            'username' => $this->config->db_username,
            'password' => $this->config->getDbPassword(),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'options' => [\PDO::ATTR_TIMEOUT => 5, \PDO::ATTR_EMULATE_PREPARES => false],
        ]]);
        DB::purge($name);

        return $this->connection = DB::connection($name);
    }

    /**
     * Column name for a logical field, or null when the project table does not have it.
     */
    protected function col(string $key): ?string
    {
        $name = $this->map[$key] ?? null;
        if (! ProjectConnectorConfig::isSafeIdentifier($name)) {
            return null;
        }
        if ($this->userColumns === null) {
            $this->userColumns = $this->db()->getSchemaBuilder()->getColumnListing($this->map['users_table']);
        }

        return in_array($name, $this->userColumns, true) ? $name : null;
    }

    /**
     * @return array{ok: bool, users?: int, error?: string}
     */
    public function testConnection(): array
    {
        try {
            $count = $this->db()->table($this->map['users_table'])->count();
            $this->db()->table($this->map['roles_table'])->limit(1)->get();

            return ['ok' => true, 'users' => $count];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $this->safeError($e)];
        }
    }

    /**
     * One page of project users with their role ids / names.
     */
    public function listPage(?string $search = null, int $page = 1, int $perPage = 50): array
    {
        $page = max(1, $page);
        $perPage = max(1, min($perPage, 200));
        $query = $this->db()->table($this->map['users_table'])->select($this->selectColumns());

        if ($search !== null && trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $query->where(function ($q) use ($term) {
                foreach (['username_column', 'email_column', 'name_column', 'employee_code_column'] as $key) {
                    if ($c = $this->col($key)) {
                        $q->orWhere($c, 'like', $term);
                    }
                }
            });
        }

        $total = $query->count();
        $rows = $query->orderBy($this->map['id_column'])->forPage($page, $perPage)->get();

        return [
            'data' => $this->attachRoles($rows->map(fn ($r) => $this->normalize((array) $r))->all()),
            'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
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

    /**
     * @return array<string, mixed>|null
     */
    public function findUser(int|string $localId): ?array
    {
        $row = $this->db()->table($this->map['users_table'])
            ->select($this->selectColumns())
            ->where($this->map['id_column'], $localId)
            ->first();

        return $row ? ($this->attachRoles([$this->normalize((array) $row)])[0] ?? null) : null;
    }

    /**
     * Write the GIAM id onto one project user. Refuses when that project user is already
     * linked to another GIAM user, or another project user already holds this GIAM id.
     */
    public function linkUser(int|string $localId, int $giamUserId, ?array $identity = null): void
    {
        $giamCol = $this->col('giam_id_column');
        if (! $giamCol) {
            throw new HttpException(422, 'The project users table has no giam_user_id column, so users cannot be linked.');
        }

        $db = $this->db();
        $table = $this->map['users_table'];
        $idCol = $this->map['id_column'];

        $db->transaction(function () use ($db, $table, $idCol, $giamCol, $localId, $giamUserId) {
            $row = $db->table($table)->where($idCol, $localId)->lockForUpdate()->first();
            if (! $row) {
                throw new HttpException(404, 'Project user not found.');
            }
            $current = $row->{$giamCol} ?? null;
            if ($current !== null && (int) $current !== $giamUserId) {
                throw new HttpException(409, 'This project user is already linked to another GIAM user.');
            }
            $other = $db->table($table)->where($giamCol, $giamUserId)->where($idCol, '!=', $localId)->exists();
            if ($other) {
                throw new HttpException(409, 'This GIAM user is already linked to a different project user.');
            }

            $update = [$giamCol => $giamUserId];
            if ($src = $this->col('identity_source_column')) {
                $update[$src] = 'giam_linked';
            }
            $db->table($table)->where($idCol, $localId)->update($update);
        });
    }

    /**
     * Remove the GIAM id from one project user (undo a link). Refuses when the row is not
     * linked to that GIAM user, so a stale screen cannot unlink someone else.
     */
    public function unlinkUser(int|string $localId, int $giamUserId): void
    {
        $giamCol = $this->col('giam_id_column');
        if (! $giamCol) {
            throw new HttpException(422, 'The project users table has no giam_user_id column.');
        }

        $db = $this->db();
        $table = $this->map['users_table'];
        $idCol = $this->map['id_column'];

        $db->transaction(function () use ($db, $table, $idCol, $giamCol, $localId, $giamUserId) {
            $row = $db->table($table)->where($idCol, $localId)->lockForUpdate()->first();
            if (! $row) {
                throw new HttpException(404, 'Project user not found.');
            }
            if ((int) ($row->{$giamCol} ?? 0) !== $giamUserId) {
                throw new HttpException(409, 'This project user is not linked to that GIAM user.');
            }

            $update = [$giamCol => null];
            if ($src = $this->col('identity_source_column')) {
                $update[$src] = 'local';
            }
            $db->table($table)->where($idCol, $localId)->update($update);
        });
    }

    /**
     * @return array<int, string>
     */
    protected function selectColumns(): array
    {
        $cols = [$this->map['id_column']];
        foreach (['username_column', 'email_column', 'name_column', 'employee_code_column', 'active_column', 'giam_id_column'] as $key) {
            if ($c = $this->col($key)) {
                $cols[] = $c;
            }
        }

        return array_values(array_unique($cols));
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    protected function normalize(array $r): array
    {
        $get = fn (string $key) => ($c = $this->col($key)) ? ($r[$c] ?? null) : null;
        $active = $get('active_column');

        return [
            'local_id' => $r[$this->map['id_column']],
            'username' => $get('username_column'),
            'email' => $get('email_column'),
            'name' => $get('name_column'),
            'employee_code' => $get('employee_code_column'),
            'is_active' => $active === null ? true : (bool) $active,
            'giam_user_id' => $get('giam_id_column') !== null ? (int) $get('giam_id_column') : null,
            'role_ids' => [],
            'role_names' => [],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $users
     * @return array<int, array<string, mixed>>
     */
    protected function attachRoles(array $users): array
    {
        if ($users === []) {
            return [];
        }
        $ids = array_column($users, 'local_id');

        $query = $this->db()->table($this->map['model_has_roles_table'] . ' as mhr')
            ->join($this->map['roles_table'] . ' as r', 'r.id', '=', 'mhr.role_id')
            ->whereIn('mhr.model_id', $ids)
            ->whereIn('mhr.model_type', ! empty($this->map['user_model_type'])
                ? [$this->map['user_model_type']]
                : ['App\\Models\\User', 'App\\User', 'user', 'users'])
            ->select(['mhr.model_id', 'r.id as role_id', 'r.name as role_name']);
        if (! empty($this->map['role_guard'])) {
            $query->where('r.guard_name', $this->map['role_guard']);
        }

        $byUser = [];
        foreach ($query->get() as $row) {
            $byUser[$row->model_id][] = ['id' => (string) $row->role_id, 'name' => $row->role_name];
        }

        foreach ($users as &$u) {
            $roles = $byUser[$u['local_id']] ?? [];
            $u['role_ids'] = array_column($roles, 'id');
            $u['role_names'] = array_column($roles, 'name');
        }

        return $users;
    }

    /**
     * Connection errors can echo host/user names; keep the message short and without the password.
     */
    protected function safeError(Throwable $e): string
    {
        $msg = $e->getMessage();
        $pw = $this->config->getDbPassword();
        if ($pw !== '') {
            $msg = str_replace($pw, '***', $msg);
        }

        return mb_substr($msg, 0, 300);
    }
}
