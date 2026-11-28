<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Strict read-only data-plane identity. No credentials of a financial
 * writer may be present in this process. This checks database permissions,
 * not yet the deployment's process isolation or complete request routing. */
final class FinancialNonWriterPrivileges
{
    public function inspect(string $identity, array $writerIdentities, bool $allowActivity = false): array
    {
        if (DB::getDriverName() !== 'mysql' || DB::transactionLevel() !== 0) {
            return ['accepted' => false, 'issues' => ['nonwriter_mysql_connection_required']];
        }
        $identities = [$identity, ...array_values($writerIdentities)];
        if (count($identities) !== 4 || count(array_filter($identities, static fn ($v): bool =>
            is_string($v) && preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $v) === 1)) !== 4
            || count(array_unique(array_map(static fn ($v) => explode('@', $v, 2)[0], $identities))) !== 4) {
            return ['accepted' => false, 'issues' => ['nonwriter_identity_not_distinct']];
        }
        $pdo = DB::connection()->getPdo();
        if ($pdo->query('SELECT CURRENT_USER()')->fetchColumn() !== $identity) {
            return ['accepted' => false, 'issues' => ['nonwriter_identity_mismatch']];
        }
        $result = $this->evaluate((string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
            $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN), $allowActivity);
        if (! app(RuntimeDatabasePrivileges::class)->noActiveRoles($pdo->query('SELECT CURRENT_ROLE()')->fetchColumn())) {
            $result['issues'][] = 'nonwriter_active_roles_unverified';
        }
        $result['accepted'] = $result['issues'] === [];
        return $result;
    }

    /** SELECT on exact schema/table scopes; optional exact activity-column
     * updates only. No routines, DDL, roles, delegation or other DML. */
    public function evaluate(string $database, array $grants, bool $allowActivity = false): array
    {
        $issues = [];
        $read = false;
        if (! preg_match('/\A[A-Za-z0-9_]+\z/', $database) || $grants === []) {
            return ['accepted' => false, 'issues' => ['nonwriter_grants_unverifiable']];
        }
        $escaped = str_replace('_', '\\_', $database);
        $activity = [];
        $requiredActivity = ['devices' => ['last_seen_at', 'updated_at'],
            'personal_access_tokens' => ['last_used_at', 'updated_at']];
        foreach ($grants as $grant) {
            // Only column-level activity updates are permitted in the
            // optional front-read account. No token/device identity or
            // revocation fields, no INSERT/DELETE, no general table UPDATE.
            if ($allowActivity && is_string($grant) && preg_match(
                '/\AGRANT UPDATE \(([^)]+)\) ON \x60'.preg_quote($database, '/').'\x60\.\x60([A-Za-z0-9_]+)\x60 TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/',
                trim($grant), $columns)) {
                $table = $columns[2];
                $names = array_map(static fn ($column) => trim(trim($column), chr(96)), explode(',', $columns[1]));
                if (! isset($requiredActivity[$table]) || array_diff($names, $requiredActivity[$table]) !== []) {
                    $issues[] = 'nonwriter_activity_columns_forbidden';
                } else {
                    $activity[$table] = array_merge($activity[$table] ?? [], $names);
                }
                continue;
            }
            if (! is_string($grant) || ! preg_match('/\AGRANT (USAGE|SELECT) ON (\S+) TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/', trim($grant), $m)) {
                $issues[] = 'nonwriter_privilege_forbidden';
                continue;
            }
            if ($m[1] === 'USAGE' && $m[2] === '*.*') continue;
            if ($m[1] !== 'SELECT' || ($m[2] !== chr(96).$escaped.chr(96).'.*'
                && ! preg_match('/\A\x60'.preg_quote($database, '/').'\x60\.\x60[A-Za-z0-9_]+\x60\z/', $m[2]))) {
                $issues[] = 'nonwriter_grant_scope_not_exact';
                continue;
            }
            $read = true;
        }
        if (! $read) $issues[] = 'nonwriter_read_grant_missing';
        if ($allowActivity) {
            foreach ($requiredActivity as $table => $columns) {
                if (array_diff($columns, $activity[$table] ?? []) !== []) {
                    $issues[] = 'nonwriter_activity_grant_missing:'.$table;
                }
            }
        }
        $issues = array_values(array_unique($issues));
        return ['accepted' => $issues === [], 'issues' => $issues];
    }
}
