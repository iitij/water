<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Dedicated review-worker connection preflight. No connection switching:
 * the worker must hold its own default PDO for the whole gated transaction.
 * This is not authentication of the business actor or authority to recognize debt.
 */
final class FinancialReviewWriterPrivileges
{
    private const DOCUMENTS = ['financial_carry_terms', 'financial_carry_reviews',
        'custody_recoverable_proposals', 'custody_recoverable_approvals'];

    public function inspect(string $expectedWorker, string $ordinaryRuntime): array
    {
        // A configured review process must be a third, distinct identity.
        // Do not accept a two-account setup as evidence of three-way isolation.
        $close = config('database.financial_close_worker_identity');
        $identities = [$expectedWorker, $ordinaryRuntime, $close];
        foreach ($identities as $identity) {
            if (! is_string($identity) || ! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identity)) {
                return ['accepted' => false, 'issues' => ['review_worker_identity_not_isolated']];
            }
        }
        if (count(array_unique(array_map(
            static fn (string $identity): string => explode('@', $identity, 2)[0], $identities
        ))) !== 3) {
            return ['accepted' => false, 'issues' => ['review_worker_identity_not_isolated']];
        }
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return ['accepted' => false, 'issues' => ['review_worker_mysql_required']];
        }
        try {
            $pdo = DB::connection()->getPdo();
            $result = $this->evaluate((string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
                (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn(),
                $expectedWorker, $ordinaryRuntime,
                $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN),
                $pdo->query('SELECT CURRENT_ROLE()')->fetchColumn());
            if ($pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() !== '+00:00') {
                $result['accepted'] = false;
                $result['issues'][] = 'review_worker_utc_session_required';
            }
            if (! app(FinancialConnectionIntegrity::class)->active()) {
                $result['accepted'] = false;
                $result['issues'][] = 'review_worker_constraints_disabled';
            }
            if (config('database.financial_trigger_metadata_routine') !== true
                || FinancialTriggerMetadata::query()->isEmpty()) {
                $result['accepted'] = false;
                $result['issues'][] = 'review_worker_metadata_unverified';
            }
            return $result;
        } catch (\Throwable) {
            return ['accepted' => false, 'issues' => ['review_worker_grants_unverifiable']];
        }
    }

    public function evaluate(string $database, string $current, string $expectedWorker,
        string $ordinaryRuntime, array $grants, mixed $roles): array
    {
        $issues = [];
        $runtime = app(RuntimeDatabasePrivileges::class);
        if (! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $expectedWorker)
            || ! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $ordinaryRuntime)
            || $current !== $expectedWorker || $expectedWorker === $ordinaryRuntime
            || explode('@', $expectedWorker, 2)[0] === explode('@', $ordinaryRuntime, 2)[0]) {
            $issues[] = 'review_worker_identity_not_isolated';
        }
        if (! $runtime->noActiveRoles($roles)) $issues[] = 'review_worker_active_roles_unverified';
        $base = $runtime->evaluate($database, $grants);
        array_push($issues, ...$base['issues']);
        $schema = chr(96).str_replace('_', '\\_', $database).chr(96).'.*';
        $prefix = chr(96).$database.chr(96).'.';
        $read = $lock = $metadata = false;
        $insert = [];
        foreach ($grants as $grant) {
            if (! is_string($grant)) continue;
            if (preg_match('/\AGRANT EXECUTE ON PROCEDURE \x60'.preg_quote($database, '/')
                .'\x60\.\x60financial_read_trigger_metadata\x60 TO /', trim($grant))) {
                $metadata = true;
                continue;
            }
            if (! preg_match('/\AGRANT ([A-Z ,]+) ON (\S+) TO /', trim($grant), $parts)) continue;
            $rights = array_map('trim', explode(',', $parts[1]));
            $scope = $parts[2];
            if ($rights === ['USAGE'] && $scope === '*.*') continue;
            if ($scope === $schema && array_diff($rights, ['SELECT', 'LOCK TABLES']) === []) {
                $read = $read || in_array('SELECT', $rights, true);
                $lock = $lock || in_array('LOCK TABLES', $rights, true);
                continue;
            }
            $table = str_starts_with($scope, $prefix) ? trim(substr($scope, strlen($prefix)), chr(96)) : '';
            if ($rights === ['INSERT'] && in_array($table, self::DOCUMENTS, true)) {
                $insert[$table] = true;
                continue;
            }
            // A separate worker may read source evidence and insert its own
            // documents, but not post money, alter control state or edit users.
            $issues[] = 'review_worker_unexpected_grant';
        }
        if (! $read) $issues[] = 'review_worker_schema_read_missing';
        if (! $lock) $issues[] = 'review_worker_lock_tables_missing';
        if (! $metadata) $issues[] = 'review_worker_metadata_execute_missing';
        if (array_diff(self::DOCUMENTS, array_keys($insert)) !== []) $issues[] = 'review_worker_document_insert_missing';
        $issues = array_values(array_unique($issues));
        return ['accepted' => $issues === [], 'issues' => $issues];
    }
}
