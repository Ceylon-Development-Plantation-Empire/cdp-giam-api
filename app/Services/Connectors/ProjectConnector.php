<?php

namespace App\Services\Connectors;

/**
 * What GIAM needs from any way of reaching a project's existing users:
 * read them with their roles, and write only the GIAM id onto one of them.
 */
interface ProjectConnector
{
    /** @return array{ok: bool, users?: int, error?: string} */
    public function testConnection(): array;

    /**
     * One page of the project's users. Rows have the keys: local_id, username, email, name,
     * employee_code, is_active, giam_user_id, role_ids, role_names.
     *
     * @return array{data: array<int, array<string, mixed>>, meta: array{current_page: int, per_page: int, total: int, last_page: int}}
     */
    public function listPage(?string $search = null, int $page = 1, int $perPage = 50): array;

    /**
     * Every matching user, read page by page so large projects are never held in memory or cut off.
     *
     * @return iterable<int, array<string, mixed>>
     */
    public function allUsers(?string $search = null): iterable;

    /** @return array<string, mixed>|null */
    public function findUser(int|string $localId): ?array;

    /**
     * @param array<string, string>|null $identity Given for an automatic link, so the project can
     *                                             verify the match itself. Null = an admin chose the account.
     */
    public function linkUser(int|string $localId, int $giamUserId, ?array $identity = null): void;

    public function unlinkUser(int|string $localId, int $giamUserId): void;
}
