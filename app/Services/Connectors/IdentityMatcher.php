<?php

namespace App\Services\Connectors;

use App\Models\User;

/**
 * Decides whether a project user row and a GIAM user are safely the same person.
 * An identifier is compared only when both sides have a value. "Verified" needs at least
 * two identifiers to agree and none to disagree. The project checks this again on its side.
 */
class IdentityMatcher
{
    public const FIELDS = ['username', 'email', 'employee_code'];

    /** @return array<string, string> */
    public function identityOf(User $user): array
    {
        return array_filter([
            'username' => (string) $user->username,
            'email' => (string) $user->email,
            'employee_code' => (string) $user->employee_code,
        ], fn (string $v) => trim($v) !== '');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{matched: array<int, string>, conflicts: array<int, string>, verified: bool}
     */
    public function compare(User $user, array $row): array
    {
        $matched = [];
        $conflicts = [];
        foreach (self::FIELDS as $field) {
            $ours = mb_strtolower(trim((string) $user->{$field}));
            $theirs = mb_strtolower(trim((string) ($row[$field] ?? '')));
            if ($ours === '' || $theirs === '') {
                continue;
            }
            $ours === $theirs ? $matched[] = $field : $conflicts[] = $field;
        }

        return ['matched' => $matched, 'conflicts' => $conflicts, 'verified' => $conflicts === [] && count($matched) >= 2];
    }
}
