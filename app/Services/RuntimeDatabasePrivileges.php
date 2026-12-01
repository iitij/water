<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Conservative grant allowlist, not a proof that raw DML is authorized. */
final class RuntimeDatabasePrivileges
{
    private const REQUIRED_ROUTINES = [
        'financial_issue_receipt_document',
        'financial_transition_receipt',
        'financial_void_receipt_atomic',
        'financial_issue_invoice_document',
        'financial_transition_invoice',
        'financial_cancel_invoice_atomic',
        'financial_record_observation',
        'financial_record_receipt_correction',
        'financial_transition_cash_session',
        'financial_record_treasury_custody',
        'financial_record_cash_control',
        'financial_record_held_cash',
        'financial_record_collection_evidence',
        'financial_create_subscriber',
        'financial_create_meter',
        'financial_replace_meter',
        'financial_read_trigger_metadata',
    ];

    /** Separate completeness from the maximum grant allowlist. Missing
     * procedures block deployment, even though they do not expand privileges. */
    public function requiredRoutineGrants(string $database,array $grants): array
    {
        $observed=[];
        $prefix='GRANT EXECUTE ON PROCEDURE '.chr(96).$database.chr(96).'.'.chr(96);
        foreach ($grants as $grant) {
            if (!is_string($grant) || !str_starts_with(trim($grant),$prefix)) continue;
            $suffix=substr(trim($grant),strlen($prefix));
            $end=strpos($suffix,chr(96).' TO ');
            if ($end!==false) $observed[]=substr($suffix,0,$end);
        }
        $missing=array_values(array_diff(self::REQUIRED_ROUTINES,$observed));
        return ['expected'=>count(self::REQUIRED_ROUTINES),'present'=>count(self::REQUIRED_ROUTINES)-count($missing),
            'missing'=>$missing,'complete'=>$missing===[]];
    }

    /** Deployment-only session probe: never run inside a financial transaction.
     * The caller uses a dedicated CLI process; reset the timestamp on exit. */
    public function trustedClock(): bool
    {
        if (DB::getDriverName()!=='mysql' || DB::transactionLevel()!==0) return false;
        $pdo=DB::connection()->getPdo();
        if ($pdo->query('SELECT @@SESSION.time_zone')->fetchColumn()!=='+00:00') return false;
        try {
            $pdo->exec('SET SESSION timestamp = 946684800');
            $clock=$pdo->query('SELECT NOW() AS simulated, SYSDATE() AS wall')->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($clock) || ($clock['simulated']??null)!=='2000-01-01 00:00:00') return false;
            $wall=strtotime(($clock['wall']??'').' UTC');
            return $wall!==false && abs(time()-$wall)<=60;
        } finally {
            $pdo->exec('SET SESSION timestamp = 0');
        }
    }

    public function inspect(): array
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return ['accepted' => false, 'issues' => ['runtime_mysql_required'],
                'close_control_write_isolated' => false, 'close_control_issues' => ['runtime_mysql_required'],
                'review_document_write_isolated' => false, 'review_document_issues' => ['runtime_mysql_required']];
        }
        $pdo = DB::connection()->getPdo();
        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
        $grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN);
        $result = $this->evaluate((string) $database, $grants, true);
        $result['required_routines']=$this->requiredRoutineGrants((string)$database,$grants);
        // SHOW GRANTS alone is insufficient where server-mandatory roles
        // or session roles add effective rights to the runtime identity.
        $roles = $pdo->query('SELECT CURRENT_ROLE()')->fetchColumn();
        if (! $this->noActiveRoles($roles)) {
            $result['accepted'] = false;
            $result['issues'][] = 'runtime_active_roles_unverified';
        }
        if ($pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() !== '+00:00') {
            $result['accepted'] = false;
            $result['issues'][] = 'runtime_utc_session_required';
        }
        if (! app(FinancialConnectionIntegrity::class)->active()) {
            $result['accepted'] = false;
            $result['issues'][] = 'runtime_connection_constraints_disabled';
        }
        // A bound operational identity must satisfy the reviewed maximum
        // write surface, not merely a list of known forbidden tables.
        // Unbound legacy QA diagnostics do not attest this property.
        $bound = is_string(config('database.financial_runtime_identity'))
            && config('database.financial_runtime_identity') !== '';
        $manifest = $bound ? $this->evaluatePostingWriteManifest((string) $database, $grants)
            : ['accepted' => false, 'issues' => ['runtime_identity_missing']];
        $result['posting_manifest_accepted'] = $manifest['accepted'];
        $result['posting_manifest_issues'] = $manifest['issues'];
        if ($bound && ! $manifest['accepted']) {
            $result['accepted'] = false;
            $result['issues'] = array_values(array_unique(array_merge($result['issues'], $manifest['issues'])));
        }
        $authority = $this->evaluateAuthorityIsolation((string) $database, $grants);
        $result['authority_write_isolated'] = $result['accepted'] && $authority['accepted'];
        $result['authority_issues'] = array_values(array_unique(array_merge($result['issues'], $authority['issues'])));
        if (! $authority['accepted']) {
            $result['accepted'] = false;
            $result['issues'] = array_values(array_unique(array_merge($result['issues'], $authority['issues'])));
        }
        $isolation = $this->evaluateCloseControlIsolation((string) $database, $grants, true);
        $result['close_control_write_isolated'] = $result['accepted'] && $isolation['accepted'];
        $result['close_control_issues'] = array_values(array_unique(array_merge($result['issues'], $isolation['issues'])));
        $documents = $this->evaluateReviewDocumentIsolation((string) $database, $grants, true);
        $result['review_document_write_isolated'] = $result['accepted'] && $documents['accepted'];
        $result['review_document_issues'] = array_values(array_unique(array_merge($result['issues'], $documents['issues'])));
        $appendOnly = $this->evaluateAppendOnlyIsolation((string) $database, $grants, true);
        $result['append_only_write_isolated'] = $result['accepted'] && $appendOnly['accepted'];
        $result['append_only_issues'] = array_values(array_unique(array_merge($result['issues'], $appendOnly['issues'])));
        $result['direct_dml_surface'] = $bound
            && $pdo->query('SELECT CURRENT_USER()')->fetchColumn() === config('database.financial_runtime_identity')
            && $this->noActiveRoles($roles)
            ? $this->directDmlSurface((string) $database, $grants)
            : ['observed' => false, 'writes' => [], 'issues' => ['runtime_identity_or_roles_unverified']];
        return $result;
    }

    /**
     * Enumerate direct DML rights, including column-level grants. This is
     * deliberately separate from the maximum allowlist: an allowed grant
     * is not evidence that SQL must pass through the PHP financial gate.
     * Never return account names or raw SHOW GRANTS strings.
     */
    public function directDmlSurface(string $database, array $grants): array
    {
        $policy = $this->evaluate($database, $grants, true);
        if (! $policy['accepted']) {
            return ['observed' => false, 'writes' => [], 'issues' => $policy['issues']];
        }
        $writes = [];
        $add = static function (string $table, string $right, array $columns) use (&$writes): void {
            sort($columns, SORT_STRING);
            $key = $table.':'.$right;
            if (isset($writes[$key])) {
                $prior = $writes[$key]['columns'];
                $columns = $prior === ['*'] || $columns === ['*'] ? ['*']
                    : array_values(array_unique(array_merge($prior, $columns)));
                sort($columns, SORT_STRING);
            }
            $writes[$key] = ['table' => $table, 'right' => $right, 'columns' => $columns];
        };
        foreach ($grants as $grant) {
            if (preg_match('/\\AGRANT (INSERT, )?UPDATE \\(([^)]+)\\) ON \\x60'.preg_quote($database, '/').'\\x60\\.\\x60([A-Za-z0-9_]+)\\x60 TO /', trim($grant), $match)) {
                $columns = array_map(static fn ($column) => trim(trim($column), chr(96)), explode(',', $match[2]));
                $add($match[3], 'UPDATE', $columns);
                if ($match[1] !== '') $add($match[3], 'INSERT', ['*']);
                continue;
            }
            if (! preg_match('/\\AGRANT ([A-Z ,]+) ON (\\S+) TO /', trim($grant), $match)) continue;
            $table = str_ends_with($match[2], '.*') ? '*'
                : trim(substr($match[2], strrpos($match[2], '.') + 1), chr(96));
            foreach (array_intersect(array_map('trim', explode(',', $match[1])), ['INSERT', 'UPDATE', 'DELETE']) as $right) {
                $add($table, $right, ['*']);
            }
        }
        ksort($writes, SORT_STRING);
        return ['observed' => true, 'writes' => array_values($writes), 'issues' => []];
    }

    /**
     * Maximum rights for the bound prospective posting worker, based on
     * reviewed operational paths. A subset is allowed; missing required
     * grants still fail the actual operation. This is not a certification
     * that every permitted raw DML statement is semantically authorized.
     */
    public function evaluatePostingWriteManifest(string $database, array $grants): array
    {
        $issues = $this->evaluate($database, $grants, true)['issues'];
        $insertOnly = FinancialPostingSurface::insertTables();
        foreach ($grants as $grant) {
            if (is_string($grant) && preg_match('/\AGRANT INSERT, UPDATE \([^)]+\) ON \x60'.preg_quote($database, '/').'\x60\.\x60([A-Za-z0-9_]+)\x60 TO /', trim($grant), $combined)) {
                if (! in_array($combined[1], $insertOnly, true)) $issues[] = 'runtime_manifest_forbidden:'.$combined[1].':insert';
                continue;
            }
            if (! is_string($grant) || ! preg_match('/\AGRANT ([A-Z ,]+) ON (\S+) TO /', trim($grant), $parts)) continue;
            $writes = array_intersect(array_map('trim', explode(',', $parts[1])), ['INSERT', 'UPDATE', 'DELETE']);
            if ($writes === []) continue;
            if (str_ends_with($parts[2], '.*')) {
                $issues[] = 'runtime_manifest_schema_write';
                continue;
            }
            $table = strtolower(trim(substr($parts[2], strrpos($parts[2], '.') + 1), chr(96)));
            $allowed = in_array($table, $insertOnly, true) ? ['INSERT'] : [];
            foreach (array_diff($writes, $allowed) as $right) {
                $issues[] = 'runtime_manifest_forbidden:'.$table.':'.strtolower($right);
            }
        }
        $issues = array_values(array_unique($issues));
        sort($issues, SORT_STRING);
        return ['accepted' => $issues === [], 'issues' => $issues];
    }

    /** A posting worker must not manufacture its own business actor,
     * permissions, device, API credential, or alter the financial policies
     * and tariff catalog used to authorize and price prospective documents.
     * Narrow activity-column grants remain permitted by the base policy. */
    public function evaluateAuthorityIsolation(string $database, array $grants): array
    {
        $issues = $this->evaluate($database, $grants, true)['issues'];
        $protected = ['users', 'roles', 'permissions', 'model_has_roles',
            'model_has_permissions', 'role_has_permissions', 'personal_access_tokens', 'devices',
            'settings', 'tariffs'];
        foreach ($grants as $grant) {
            if (! is_string($grant) || ! preg_match('/\\AGRANT ([A-Z ,]+) ON (\\S+) TO /', trim($grant), $parts)) continue;
            $rights = array_map('trim', explode(',', $parts[1]));
            if (array_intersect($rights, ['INSERT', 'UPDATE', 'DELETE']) === []) continue;
            $scope = $parts[2];
            if (str_ends_with($scope, '.*')) {
                $issues[] = 'runtime_authority_schema_write';
                continue;
            }
            $table = strtolower(trim(substr($scope, strrpos($scope, '.') + 1), chr(96)));
            if (in_array($table, $protected, true)) $issues[] = 'runtime_authority_table_write:'.$table;
        }
        $issues = array_values(array_unique($issues));
        sort($issues, SORT_STRING);
        return ['accepted' => $issues === [], 'issues' => $issues];
    }

    /** Defense in depth for immutable registry and ledger evidence. Ledger
     * UPDATE remains available for exact meter retirement, but never DELETE.
     * Not a complete application privilege manifest. */
    public function evaluateAppendOnlyIsolation(string $database, array $grants, bool $allowActivity = false): array
    {
        $base = $this->evaluate($database, $grants, $allowActivity);
        $issues = $base['issues'];
        $appendOnly = ['financial_posting_operations', 'financial_posting_events',
            'treasury_postings', 'payment_allocation_revisions', 'payment_allocations', 'cash_session_fundings',
            'cash_handovers', 'treasury_transfer_receipts', 'custody_shortage_recoveries',
            'treasury_held_cash_liabilities', 'treasury_held_cash_assignments',
            'treasury_held_cash_payout_authorizations', 'treasury_held_cash_payout_cancellations',
            'treasury_held_cash_payouts', 'treasury_held_cash_credits',
            'held_cash_release_proposals', 'held_cash_release_withdrawals',
            'held_cash_release_journal', 'held_cash_shadow_reinstatements',
            'payment_refunds', 'payment_account_transfers',
            'invoice_items', 'invoice_tariff_lines', 'audit_events', 'treasury_transfers', 'treasury_cash_counts', 'treasury_cash_count_reviews', 'treasury_cash_adjustments', 'bank_statements', 'bank_statement_lines', 'bank_statement_matches', 'treasury_bank_fees',
            'treasury_bank_collections', 'treasury_late_cash_receipts', 'treasury_accounts'];
        foreach ($grants as $grant) {
            if (! is_string($grant) || ! preg_match('/\AGRANT ([A-Z ,]+) ON (\S+) TO /', trim($grant), $parts)) continue;
            $privileges = array_map('trim', explode(',', $parts[1]));
            if (array_intersect($privileges, ['UPDATE', 'DELETE']) === []) continue;
            $scope = $parts[2];
            if (str_ends_with($scope, '.*')) {
                $issues[] = 'runtime_append_only_schema_mutation';
                continue;
            }
            $table = strtolower(trim(substr($scope, strrpos($scope, '.') + 1), chr(96)));
            if (in_array($table, $appendOnly, true)
                || (in_array($table, ['transactions', 'invoices', 'payments',
                    'cash_sessions', 'late_receipt_reviews', 'noncash_collection_claims'], true)
                    && in_array('DELETE', $privileges, true))) {
                $issues[] = 'runtime_append_only_table_mutation:'.$table;
            }
        }
        $issues = array_values(array_unique($issues));
        sort($issues, SORT_STRING);
        return ['accepted' => $issues === [], 'issues' => $issues];
    }

    /** Separate operational identity from the privileged close coordinator.
     * A broad DML allowlist is deliberately insufficient for this check. */
    public function evaluateCloseControlIsolation(string $database, array $grants, bool $allowActivity = false): array
    {
        $base = $this->evaluate($database, $grants, $allowActivity);
        $issues = $base['issues'];
        $protected = ['financial_scopes', 'financial_periods', 'financial_close_commands', 'financial_period_closures'];
        foreach ($grants as $grant) {
            if (! is_string($grant) || ! preg_match('/\\AGRANT ([A-Z ,]+) ON (\\S+) TO /', trim($grant), $parts)) continue;
            $privileges = array_map('trim', explode(',', $parts[1]));
            if (array_intersect($privileges, ['INSERT', 'UPDATE', 'DELETE']) === []) continue;
            $scope = $parts[2];
            if (str_ends_with($scope, '.*')) {
                $issues[] = 'runtime_close_control_schema_write';
                continue;
            }
            $table = strtolower(trim(substr($scope, strrpos($scope, '.') + 1), chr(96)));
            if (in_array($table, $protected, true)) $issues[] = 'runtime_close_control_table_write';
        }
        $issues = array_values(array_unique($issues));
        return ['accepted' => $issues === [], 'issues' => $issues];
    }

    /** Candidate review services need a separate narrowly authorized writer.
     * Ordinary application DML must not be able to manufacture attestations.
     * This is a grant diagnostic, not proof of that writer's implementation.
     */
    public function evaluateReviewDocumentIsolation(string $database, array $grants, bool $allowActivity = false): array
    {
        $base = $this->evaluate($database, $grants, $allowActivity);
        $issues = $base['issues'];
        $protected = ['financial_carry_terms', 'financial_carry_reviews',
            'custody_recoverable_proposals', 'custody_recoverable_approvals'];
        foreach ($grants as $grant) {
            if (! is_string($grant) || ! preg_match('/\AGRANT ([A-Z ,]+) ON (\S+) TO /', trim($grant), $parts)) continue;
            $privileges = array_map('trim', explode(',', $parts[1]));
            if (array_intersect($privileges, ['INSERT', 'UPDATE', 'DELETE']) === []) continue;
            $scope = $parts[2];
            if (str_ends_with($scope, '.*')) {
                $issues[] = 'runtime_review_document_schema_write';
                continue;
            }
            $table = strtolower(trim(substr($scope, strrpos($scope, '.') + 1), chr(96)));
            if (in_array($table, $protected, true)) $issues[] = 'runtime_review_document_table_write';
        }
        $issues = array_values(array_unique($issues));
        return ['accepted' => $issues === [], 'issues' => $issues];
    }

    public function noActiveRoles(mixed $roles): bool
    {
        // MySQL returns NONE; MariaDB may return SQL NULL.
        return $roles === null || $roles === 'NONE';
    }

    /** No raw grant strings are returned: MariaDB can include credential hashes. */
    public function evaluate(string $database, array $grants, bool $allowActivity = false): array
    {
        $issues = [];
        $hasDml = false;
        if (! preg_match('/\A[A-Za-z0-9_]+\z/', $database) || $grants === []) {
            return ['accepted' => false, 'issues' => ['runtime_grants_unverifiable']];
        }
        $escapedSchema = str_replace('_', '\\_', $database);
        foreach ($grants as $grant) {
            // HTTP posting workers may update the same narrow activity
            // columns as the front-read worker. Review and close policies
            // call evaluate() without this exception.
            if ($allowActivity && is_string($grant) && preg_match(
                '/\AGRANT (INSERT, )?UPDATE \(([^)]+)\) ON \x60'.preg_quote($database, '/').'\x60\.\x60([A-Za-z0-9_]+)\x60 TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/',
                trim($grant), $activity)) {
                $allowed = ['devices' => ['last_seen_at', 'updated_at'],
                    'personal_access_tokens' => ['last_used_at', 'updated_at'],
];
                $columns = array_map(static fn ($column) => trim(trim($column), chr(96)), explode(',', $activity[2]));
                $table = $activity[3];
                $insert = $activity[1] !== '';
                if (isset($allowed[$table]) && array_diff($columns, $allowed[$table]) === []
                    && (! $insert || in_array($table, ['cash_sessions', 'noncash_collection_claims', 'late_receipt_reviews', 'invoices', 'payments', 'readings'], true))) {
                    $hasDml = true;
                    continue;
                }
                $issues[] = 'runtime_activity_columns_forbidden';
                continue;
            }
            if ($allowActivity && is_string($grant) && preg_match('/\AGRANT EXECUTE ON PROCEDURE \x60'.preg_quote($database, '/').'\x60\.\x60(?:financial_issue_receipt_document|financial_transition_receipt|financial_void_receipt_atomic|financial_issue_invoice_document|financial_transition_invoice|financial_cancel_invoice_atomic|financial_record_observation|financial_record_receipt_correction|financial_transition_cash_session|financial_record_treasury_custody|financial_record_cash_control|financial_record_held_cash|financial_record_collection_evidence|financial_create_subscriber|financial_create_meter|financial_replace_meter)\x60 TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/', trim($grant))) {
                continue;
            }
            if (is_string($grant) && preg_match('/\AGRANT EXECUTE ON PROCEDURE \x60'.preg_quote($database, '/').'\x60\.\x60financial_read_trigger_metadata\x60 TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/', trim($grant))) {
                continue;
            }
            if (! is_string($grant) || ! preg_match('/\AGRANT ([A-Z ,]+) ON (\S+) TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/', trim($grant), $parts)) {
                $issues[] = 'runtime_grant_unrecognized_or_delegated';
                continue;
            }
            $privileges = array_map('trim', explode(',', $parts[1]));
            $scope = $parts[2];
            if ($privileges === ['USAGE'] && $scope === '*.*') continue;
            // MySQL FOR UPDATE requires SELECT plus UPDATE, DELETE or LOCK TABLES.
            // Exact-schema LOCK TABLES does not grant a right to mutate control rows.
            if (in_array('LOCK TABLES', $privileges, true)
                && array_diff($privileges, ['SELECT', 'LOCK TABLES']) === []
                && $scope === chr(96).$escapedSchema.chr(96).'.*') {
                $hasDml = $hasDml || in_array('SELECT', $privileges, true);
                continue;
            }
            if (array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']) !== []) {
                $issues[] = 'runtime_privilege_exceeds_dml';
                continue;
            }
            // Schema wildcard grants are unsafe with unescaped underscores.
            // Table grants use exact identifiers rather than database patterns.
            $schemaAllowed = $scope === chr(96).$escapedSchema.chr(96).'.*';
            $tableAllowed = preg_match('/\A\x60'.preg_quote($database, '/').'\x60\.\x60[A-Za-z0-9_]+\x60\z/', $scope) === 1;
            if (! $schemaAllowed && ! $tableAllowed) {
                $issues[] = 'runtime_grant_scope_not_exact';
                continue;
            }
            $hasDml = true;
        }
        if (! $hasDml) $issues[] = 'runtime_dml_grant_missing';
        return ['accepted' => $issues === [], 'issues' => array_values(array_unique($issues))];
    }
}
