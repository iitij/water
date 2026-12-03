<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Candidate close-control identity: never grants business approval authority. */
final class FinancialCloseWriterPrivileges
{
    private const REQUIRED = [
        'financial_scopes' => 'UPDATE',
        'financial_periods' => 'UPDATE',
        'financial_close_commands' => 'INSERT',
        'financial_period_closures' => 'INSERT',
    ];

    public function inspect(string $expected, string $runtime, string $review): array
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return ['accepted' => false, 'issues' => ['close_worker_mysql_required']];
        }
        try {
            $pdo = DB::connection()->getPdo();
            $result = $this->evaluate((string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
                (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn(), $expected, $runtime, $review,
                $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN),
                $pdo->query('SELECT CURRENT_ROLE()')->fetchColumn());
            if ($pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() !== '+00:00'
                || ! app(FinancialConnectionIntegrity::class)->active()) {
                $result['issues'][] = 'close_worker_session_unverified';
            }
            if (config('database.financial_trigger_metadata_routine') !== true
                || FinancialTriggerMetadata::query()->isEmpty()) {
                $result['issues'][] = 'close_worker_metadata_unverified';
            }
            $result['accepted'] = $result['issues'] === [];
            return $result;
        } catch (\Throwable) {
            return ['accepted' => false, 'issues' => ['close_worker_grants_unverifiable']];
        }
    }

    public function evaluate(string $database, string $current, string $expected, string $runtime,
        string $review, array $grants, mixed $roles): array
    {
        $policy = app(RuntimeDatabasePrivileges::class);
        $issues = $policy->evaluate($database, $grants)['issues'];
        $identities = [$expected, $runtime, $review];
        foreach ($identities as $identity) {
            if (! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identity)) {
                $issues[] = 'close_worker_identity_not_isolated';
            }
        }
        if ($current !== $expected || count(array_unique(array_map(
            static fn (string $identity): string => explode('@', $identity, 2)[0], $identities
        ))) !== 3) {
            $issues[] = 'close_worker_identity_not_isolated';
        }
        if (! $policy->noActiveRoles($roles)) $issues[] = 'close_worker_active_roles_unverified';

        $schema = chr(96).str_replace('_', '\\_', $database).chr(96).'.*';
        $prefix = chr(96).$database.chr(96).'.';
        $read = $lock = $metadata = false;
        $writes = [];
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
            if (isset(self::REQUIRED[$table]) && $rights === [self::REQUIRED[$table]]) {
                $writes[$table] = true;
                continue;
            }
            $issues[] = 'close_worker_unexpected_grant';
        }
        if (! $read) $issues[] = 'close_worker_schema_read_missing';
        if (! $lock) $issues[] = 'close_worker_lock_tables_missing';
        if (! $metadata) $issues[] = 'close_worker_metadata_execute_missing';
        if (array_diff(array_keys(self::REQUIRED), array_keys($writes)) !== []) {
            $issues[] = 'close_worker_control_write_missing';
        }
        $issues = array_values(array_unique($issues));
        return ['accepted' => $issues === [], 'issues' => $issues];
    }
}
