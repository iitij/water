<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Strict read-only data-plane identity. No credentials of a financial
 * writer may be present in this process. This checks database permissions,
 * not yet the deployment's process isolation or complete request routing. */
final class FinancialNonWriterPrivileges
{
    public function inspect(string $identity, array $writerIdentities): array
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
            $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN));
        if (! app(RuntimeDatabasePrivileges::class)->noActiveRoles($pdo->query('SELECT CURRENT_ROLE()')->fetchColumn())) {
            $result['issues'][] = 'nonwriter_active_roles_unverified';
        }
        $result['accepted'] = $result['issues'] === [];
        return $result;
    }

    /** Only SELECT on exact schema/table scopes; no routines, DDL, roles,
     * delegation or DML, even on otherwise nonfinancial tables. */
    public function evaluate(string $database, array $grants): array
    {
        $issues = [];
        $read = false;
        if (! preg_match('/\A[A-Za-z0-9_]+\z/', $database) || $grants === []) {
            return ['accepted' => false, 'issues' => ['nonwriter_grants_unverifiable']];
        }
        $escaped = str_replace('_', '\\_', $database);
        foreach ($grants as $grant) {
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
        $issues = array_values(array_unique($issues));
        return ['accepted' => $issues === [], 'issues' => $issues];
    }
}
