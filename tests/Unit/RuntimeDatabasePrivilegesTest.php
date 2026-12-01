<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RuntimeDatabasePrivileges;
use PHPUnit\Framework\TestCase;

final class RuntimeDatabasePrivilegesTest extends TestCase
{
    private const USAGE = "GRANT USAGE ON *.* TO 'runtime'@'localhost'";

    public function test_direct_dml_surface_reports_narrow_and_table_grants_without_account_names(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $read = "GRANT SELECT, LOCK TABLES ON \x60water\\_test\x60.* TO 'runtime'@'localhost'";
        $insert = "GRANT INSERT ON \x60water_test\x60.\x60transactions\x60 TO 'runtime'@'localhost'";
        $narrow = "GRANT UPDATE (\x60updated_at\x60, \x60last_seen_at\x60) ON \x60water_test\x60.\x60devices\x60 TO 'runtime'@'localhost'";
        $surface = $service->directDmlSurface('water_test', [self::USAGE, $read, $insert, $narrow]);
        self::assertSame(['observed' => true, 'writes' => [
            ['table' => 'devices', 'right' => 'UPDATE', 'columns' => ['last_seen_at', 'updated_at']],
            ['table' => 'transactions', 'right' => 'INSERT', 'columns' => ['*']],
        ], 'issues' => []], $surface);
        self::assertSame(['observed' => true, 'writes' => [], 'issues' => []],
            $service->directDmlSurface('water_test', [self::USAGE, $read]));
        $removed = "GRANT UPDATE (\x60invoice_id\x60, \x60is_invoiced\x60) ON \x60water_test\x60.\x60readings\x60 TO 'runtime'@'localhost'";
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [self::USAGE, $read, $removed])['accepted']);
        foreach (['noncash_collection_claims', 'late_receipt_reviews'] as $table) {
            $removedDecision = "GRANT INSERT, UPDATE (\x60status\x60, \x60payment_id\x60) ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
            self::assertFalse($service->directDmlSurface('water_test', [self::USAGE, $read, $removedDecision])['observed']);
            self::assertFalse($service->evaluatePostingWriteManifest('water_test', [self::USAGE, $read, $removedDecision])['accepted']);
        }
        $bad = $service->directDmlSurface('water_test', [self::USAGE, $read, $narrow.' WITH GRANT OPTION']);
        self::assertFalse($bad['observed']);
        self::assertSame([], $bad['writes']);
    }

    public function test_operation_families_cover_the_entire_current_mysql_posting_manifest(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $workflow = file_get_contents(__DIR__.'/../../.github/workflows/financial-full-schema-isolation.yml');
        preg_match_all("/^\s+GRANT (INSERT(?:, UPDATE \([^)]+\))?|UPDATE \([^)]+\)) ON water_test\.([a-z_]+) TO 'water_full_runtime'@'%';$/m", $workflow, $matches, PREG_SET_ORDER);
        self::assertNotEmpty($matches);
        $grants = [self::USAGE];
        foreach ($matches as $match) {
            $rights = preg_replace_callback('/\(([^)]+)\)/', static fn ($m) => '('.
                implode(', ', array_map(static fn ($c) => chr(96).trim($c).chr(96), explode(',', $m[1]))).')', $match[1]);
            $grants[] = "GRANT {$rights} ON \x60water_test\x60.\x60{$match[2]}\x60 TO 'runtime'@'localhost'";
        }
        self::assertTrue($service->evaluatePostingWriteManifest('water_test', $grants)['accepted']);
        $surface = $service->directDmlSurface('water_test', $grants);
        $report = \App\Services\FinancialPostingSurface::classify($surface);
        self::assertTrue($report['observed']);
        self::assertSame([], $report['unclassified']);
        self::assertSame(count($surface['writes']), $report['financial_direct_rights'] + count($report['activity_rights']));
        self::assertTrue($report['no_direct_financial_dml']);
        self::assertSame(0, $report['financial_direct_rights']);
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', array_merge($grants, [
            "GRANT INSERT ON \x60water_test\x60.\x60audit_events\x60 TO 'runtime'@'localhost'",
        ]))['accepted']);
        $mapped = \App\Services\FinancialPostingSurface::insertTables();
        self::assertSame(count($mapped), count(array_unique($mapped)));
        $actual = array_column(array_filter($surface['writes'], static fn ($w) => $w['right'] === 'INSERT'), 'table');
        sort($actual);
        sort($mapped);
        self::assertSame($mapped, $actual);
        self::assertFalse(\App\Services\FinancialPostingSurface::classify(['observed' => false, 'writes' => [], 'issues' => []])['no_direct_financial_dml']);
        self::assertFalse(\App\Services\FinancialPostingSurface::classify(['observed' => true, 'writes' => [
            ['table' => 'future_table', 'right' => 'INSERT', 'columns' => ['*']],
        ], 'issues' => []])['no_direct_financial_dml']);
        self::assertTrue(\App\Services\FinancialPostingSurface::classify(['observed' => true, 'writes' => [
            ['table' => 'devices', 'right' => 'UPDATE', 'columns' => ['last_seen_at']],
        ], 'issues' => []])['no_direct_financial_dml']);
    }

    public function test_active_or_unverifiable_session_roles_are_not_accepted(): void
    {
        $service = new RuntimeDatabasePrivileges();
        self::assertTrue($service->noActiveRoles('NONE'));
        self::assertTrue($service->noActiveRoles(null));
        foreach (['', false, 'admin_role', 'readonly_role', 'role_a,role_b', 'NONE,admin_role'] as $roles) {
            self::assertFalse($service->noActiveRoles($roles));
        }
    }

    public function test_accepts_exact_dml_scopes_without_global_access(): void
    {
        $service = new RuntimeDatabasePrivileges();
        foreach ([
            "GRANT SELECT, INSERT, UPDATE, DELETE ON \x60water\\_test\x60.* TO \x60runtime\x60@\x60%\x60",
            "GRANT SELECT, INSERT ON \x60water_test\x60.\x60transactions\x60 TO 'runtime'@'localhost'",
        ] as $grant) {
            self::assertSame(['accepted' => true, 'issues' => []], $service->evaluate('water_test', [self::USAGE, $grant]));
        }
    }

    public function test_only_named_read_only_metadata_routine_execute_is_allowed(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $safe = "GRANT SELECT ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'";
        $routine = "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_read_trigger_metadata\x60 TO 'runtime'@'localhost'";
        self::assertTrue($service->evaluate('water_test', [self::USAGE, $safe, $routine])['accepted']);
        foreach ([str_replace('financial_read_trigger_metadata', 'other_proc', $routine), $routine.' WITH GRANT OPTION',
            str_replace('water_test', 'other', $routine)] as $bad) {
            self::assertFalse($service->evaluate('water_test', [self::USAGE, $safe, $bad])['accepted']);
        }
    }

    public function test_only_exact_schema_lock_tables_is_allowed_without_close_control_dml(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $safe = "GRANT SELECT, INSERT ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'";
        $locking = "GRANT LOCK TABLES ON \x60water\\_test\x60.* TO 'runtime'@'localhost'";
        self::assertTrue($service->evaluate('water_test', [self::USAGE, $safe, $locking])['accepted']);
        self::assertTrue($service->evaluateCloseControlIsolation('water_test', [self::USAGE, $safe, $locking])['accepted']);
        foreach ([
            "GRANT LOCK TABLES ON *.* TO 'runtime'@'localhost'",
            "GRANT LOCK TABLES ON \x60water_test\x60.* TO 'runtime'@'localhost'",
            "GRANT LOCK TABLES ON \x60other\x60.* TO 'runtime'@'localhost'",
            $locking.' WITH GRANT OPTION',
            str_replace('LOCK TABLES', 'LOCK TABLES, UPDATE', $locking),
        ] as $bad) {
            self::assertFalse($service->evaluate('water_test', [self::USAGE, $safe, $bad])['accepted']);
            self::assertFalse($service->evaluateCloseControlIsolation('water_test', [self::USAGE, $safe, $bad])['accepted']);
        }
    }

    public function test_close_control_isolation_rejects_broad_and_direct_writes(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $ordinary = "GRANT SELECT, INSERT, UPDATE, DELETE ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'";
        $read = "GRANT SELECT ON \x60water\\_test\x60.* TO 'runtime'@'localhost'";
        $routine = "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_read_trigger_metadata\x60 TO 'runtime'@'localhost'";
        $safe = [self::USAGE, $ordinary, $read, $routine];
        self::assertTrue($service->evaluateCloseControlIsolation('water_test', $safe)['accepted']);
        foreach (['financial_scopes', 'financial_periods', 'financial_close_commands', 'financial_period_closures'] as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $privilege) {
                $grant = "GRANT {$privilege} ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
                self::assertTrue($service->evaluate('water_test', [...$safe, $grant])['accepted']);
                $result = $service->evaluateCloseControlIsolation('water_test', [...$safe, $grant]);
                self::assertFalse($result['accepted']);
                self::assertContains('runtime_close_control_table_write', $result['issues']);
            }
        }
        $broad = "GRANT SELECT, INSERT, UPDATE, DELETE ON \x60water\\_test\x60.* TO 'runtime'@'localhost'";
        self::assertTrue($service->evaluate('water_test', [self::USAGE, $broad])['accepted']);
        self::assertSame(['accepted' => false, 'issues' => ['runtime_close_control_schema_write']],
            $service->evaluateCloseControlIsolation('water_test', [self::USAGE, $broad]));
        self::assertFalse($service->evaluateCloseControlIsolation('water_test', [])['accepted']);
        self::assertFalse($service->evaluateCloseControlIsolation('water_test', [...$safe, str_replace('financial_read_trigger_metadata', 'other_proc', $routine)])['accepted']);
    }

    public function test_append_only_isolation_rejects_evidence_mutation_but_permits_meter_retirement(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $safe = [self::USAGE,
            "GRANT SELECT, LOCK TABLES ON \x60water\\_test\x60.* TO 'runtime'@'localhost'",
            "GRANT INSERT, UPDATE ON \x60water_test\x60.\x60transactions\x60 TO 'runtime'@'localhost'",
            "GRANT INSERT ON \x60water_test\x60.\x60financial_posting_operations\x60 TO 'runtime'@'localhost'"];
        self::assertTrue($service->evaluateAppendOnlyIsolation('water_test', $safe)['accepted']);
        foreach (['financial_posting_operations', 'financial_posting_events', 'treasury_postings',
            'payment_allocation_revisions', 'payment_allocations', 'cash_session_fundings', 'cash_handovers',
            'treasury_transfer_receipts', 'custody_shortage_recoveries',
            'treasury_held_cash_liabilities', 'treasury_held_cash_assignments',
            'treasury_held_cash_payout_authorizations', 'treasury_held_cash_payout_cancellations',
            'treasury_held_cash_payouts', 'treasury_held_cash_credits',
            'held_cash_release_proposals', 'held_cash_release_withdrawals',
            'held_cash_release_journal', 'held_cash_shadow_reinstatements',
            'payment_refunds', 'payment_account_transfers',
            'invoice_items', 'invoice_tariff_lines', 'audit_events', 'treasury_transfers', 'treasury_cash_counts', 'treasury_cash_count_reviews', 'treasury_cash_adjustments',
            'treasury_bank_collections', 'treasury_late_cash_receipts', 'treasury_accounts'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $privilege) {
                $grant = "GRANT {$privilege} ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
                $result = $service->evaluateAppendOnlyIsolation('water_test', [...$safe, $grant]);
                self::assertFalse($result['accepted']);
                self::assertContains('runtime_append_only_table_mutation:'.$table, $result['issues']);
            }
        }
        foreach (['invoices', 'payments', 'cash_sessions', 'late_receipt_reviews', 'noncash_collection_claims'] as $table) {
            $update = "GRANT INSERT, UPDATE ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
            self::assertTrue($service->evaluateAppendOnlyIsolation('water_test', [...$safe, $update])['accepted']);
            $delete = "GRANT DELETE ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
            $result = $service->evaluateAppendOnlyIsolation('water_test', [...$safe, $update, $delete]);
            self::assertFalse($result['accepted']);
            self::assertContains('runtime_append_only_table_mutation:'.$table, $result['issues']);
        }
        foreach (["GRANT DELETE ON \x60water_test\x60.\x60transactions\x60 TO 'runtime'@'localhost'",
            "GRANT DELETE ON \x60water_test\x60.\x60treasury_accounts\x60 TO 'runtime'@'localhost'",
            "GRANT UPDATE ON \x60water\\_test\x60.* TO 'runtime'@'localhost'"] as $grant) {
            self::assertFalse($service->evaluateAppendOnlyIsolation('water_test', [...$safe, $grant])['accepted']);
        }
    }

    public function test_bound_posting_manifest_rejects_unreviewed_table_writes(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $safe = [self::USAGE,
            "GRANT SELECT, LOCK TABLES ON \x60water\\_test\x60.* TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_record_cash_control\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_record_held_cash\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_record_collection_evidence\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_issue_receipt_document\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_transition_receipt\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_issue_invoice_document\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_transition_invoice\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_record_observation\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_record_receipt_correction\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_transition_cash_session\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_record_treasury_custody\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_create_subscriber\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_create_meter\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_replace_meter\x60 TO 'runtime'@'localhost'",
            "GRANT UPDATE (\x60last_used_at\x60, \x60updated_at\x60) ON \x60water_test\x60.\x60personal_access_tokens\x60 TO 'runtime'@'localhost'"];
        self::assertTrue($service->evaluatePostingWriteManifest('water_test', $safe)['accepted']);
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_attach_observation_image\x60 TO 'runtime'@'localhost'"])['accepted']);
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_capture_observation_intent\x60 TO 'runtime'@'localhost'"])['accepted']);
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_post_treasury_source\x60 TO 'runtime'@'localhost'"])['accepted']);
        foreach ([
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_refresh_meter_balance\x60 TO 'runtime'@'localhost'",
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_refresh_subscriber_balance\x60 TO 'runtime'@'localhost'",
        ] as $retiredGrant) {
            self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,$retiredGrant])['accepted']);
        }
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_record_operation\x60 TO 'runtime'@'localhost'"])['accepted']);
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_append_allocation_snapshot\x60 TO 'runtime'@'localhost'"])['accepted']);
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
"GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_append_source_ledger\x60 TO 'runtime'@'localhost'"])['accepted']);
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT EXECUTE ON PROCEDURE \x60water_test\x60.\x60financial_append_collection_treasury\x60 TO 'runtime'@'localhost'"])['accepted']);
        foreach (["GRANT INSERT ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'",
            "GRANT INSERT, UPDATE (\x60updated_at\x60) ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'"] as $grant) {
            self::assertContains('runtime_manifest_forbidden:payments:insert',
                $service->evaluatePostingWriteManifest('water_test', [...$safe, $grant])['issues']);
        }
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT UPDATE (\x60voided_at\x60, \x60updated_at\x60) ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'"])['accepted']);
        foreach (['squares' => 'UPDATE', 'historical_invoice_corrections' => 'INSERT',
            'held_cash_release_journal' => 'INSERT', 'settings' => 'UPDATE',
            'transactions' => 'INSERT', 'treasury_accounts' => 'INSERT', 'treasury_transfers' => 'INSERT', 'treasury_transfer_receipts' => 'INSERT', 'cash_handovers' => 'INSERT', 'cash_sessions' => 'INSERT', 'cash_session_fundings' => 'INSERT', 'payment_refunds' => 'INSERT', 'payment_account_transfers' => 'INSERT', 'readings' => 'INSERT', 'invoices' => 'INSERT', 'invoice_items' => 'INSERT', 'invoice_tariff_lines' => 'INSERT', 'treasury_bank_collections' => 'INSERT', 'treasury_late_cash_receipts' => 'INSERT', 'meters' => 'INSERT', 'payments' => 'DELETE', 'document_sequences' => 'INSERT',
            'treasury_held_cash_payout_cancellations' => 'UPDATE'] as $table => $right) {
            $grant = "GRANT {$right} ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
            self::assertTrue($service->evaluate('water_test', [...$safe, $grant], true)['accepted']);
            $result = $service->evaluatePostingWriteManifest('water_test', [...$safe, $grant]);
            self::assertFalse($result['accepted']);
            self::assertContains('runtime_manifest_forbidden:'.$table.':'.strtolower($right), $result['issues']);
        }
        foreach (['custody_shortage_recoveries', 'treasury_cash_counts', 'treasury_cash_count_reviews', 'treasury_cash_adjustments',
            'treasury_held_cash_liabilities', 'treasury_held_cash_assignments', 'treasury_held_cash_payout_authorizations',
            'treasury_held_cash_payout_cancellations', 'treasury_held_cash_payouts', 'treasury_held_cash_credits',
            'late_receipt_reviews', 'noncash_collection_claims', 'treasury_postings', 'subscribers'] as $table) {
            $grant = "GRANT INSERT ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
            $result = $service->evaluatePostingWriteManifest('water_test', [...$safe, $grant]);
            self::assertFalse($result['accepted']);
            self::assertContains('runtime_manifest_forbidden:'.$table.':insert', $result['issues']);
        }
        foreach (['meters', 'subscribers', 'document_sequences', 'cash_sessions', 'noncash_collection_claims', 'late_receipt_reviews', 'invoices', 'payments', 'readings'] as $table) {
            $broadUpdate = "GRANT UPDATE ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
            self::assertContains('runtime_manifest_forbidden:'.$table.':update',
                $service->evaluatePostingWriteManifest('water_test', [...$safe, $broadUpdate])['issues']);
            $badColumn = "GRANT UPDATE (\x60id\x60) ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
            self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe, $badColumn])['accepted']);
        }
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe,
            "GRANT UPDATE (\x60amount_paid\x60, \x60status\x60) ON \x60water_test\x60.\x60invoices\x60 TO 'runtime'@'localhost'"])['accepted']);
        $directMeter = "GRANT UPDATE (\x60balance\x60) ON \x60water_test\x60.\x60meters\x60 TO 'runtime'@'localhost'";
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe, $directMeter])['accepted']);
        $directSubscriber = "GRANT UPDATE (\x60balance\x60) ON \x60water_test\x60.\x60subscribers\x60 TO 'runtime'@'localhost'";
        self::assertFalse($service->evaluatePostingWriteManifest('water_test', [...$safe, $directSubscriber])['accepted']);
        $broad = "GRANT INSERT ON \x60water\\_test\x60.* TO 'runtime'@'localhost'";
        self::assertContains('runtime_manifest_schema_write',
            $service->evaluatePostingWriteManifest('water_test', [...$safe, $broad])['issues']);
    }

    public function test_posting_worker_cannot_mutate_authority_or_credentials(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $safe = [self::USAGE,
            "GRANT SELECT, LOCK TABLES ON \x60water\\_test\x60.* TO 'runtime'@'localhost'",
            "GRANT INSERT ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'",
            "GRANT UPDATE (\x60last_seen_at\x60, \x60updated_at\x60) ON \x60water_test\x60.\x60devices\x60 TO 'runtime'@'localhost'",
            "GRANT UPDATE (\x60last_used_at\x60, \x60updated_at\x60) ON \x60water_test\x60.\x60personal_access_tokens\x60 TO 'runtime'@'localhost'"];
        self::assertTrue($service->evaluateAuthorityIsolation('water_test', $safe)['accepted']);
        foreach (['users', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions',
            'role_has_permissions', 'personal_access_tokens', 'devices', 'settings', 'tariffs'] as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $privilege) {
                $grant = "GRANT {$privilege} ON \x60water_test\x60.\x60{$table}\x60 TO 'runtime'@'localhost'";
                self::assertTrue($service->evaluate('water_test', [...$safe, $grant], true)['accepted']);
                $result = $service->evaluateAuthorityIsolation('water_test', [...$safe, $grant]);
                self::assertFalse($result['accepted']);
                self::assertContains('runtime_authority_table_write:'.$table, $result['issues']);
            }
        }
        $broad = "GRANT INSERT ON \x60water\\_test\x60.* TO 'runtime'@'localhost'";
        self::assertContains('runtime_authority_schema_write',
            $service->evaluateAuthorityIsolation('water_test', [...$safe, $broad])['issues']);
    }

    public function test_runtime_activity_grants_are_narrow_and_not_allowed_for_privileged_workers(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $safe = [self::USAGE,
            "GRANT SELECT, LOCK TABLES ON \x60water\\_test\x60.* TO 'runtime'@'localhost'",
            "GRANT INSERT ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'"];
        $activity = "GRANT UPDATE (\x60last_seen_at\x60, \x60updated_at\x60) ON \x60water_test\x60.\x60devices\x60 TO 'runtime'@'localhost'";
        $token = str_replace(['last_seen_at', 'devices'], ['last_used_at', 'personal_access_tokens'], $activity);
        self::assertTrue($service->evaluate('water_test', [...$safe, $activity, $token], true)['accepted']);
        self::assertTrue($service->evaluateAppendOnlyIsolation('water_test', [...$safe, $activity, $token], true)['accepted']);
        self::assertFalse($service->evaluate('water_test', [...$safe, $activity, $token])['accepted']);
        foreach ([str_replace('last_seen_at', 'revoked_at', $activity),
            str_replace('last_used_at', 'abilities', $token),
            str_replace('devices', 'invoices', $activity),
            str_replace('water_test', 'other', $activity), $activity.' WITH GRANT OPTION'] as $bad) {
            self::assertFalse($service->evaluate('water_test', [...$safe, $bad], true)['accepted']);
        }
    }

    public function test_rejects_elevated_unknown_global_and_wildcard_grants(): void
    {
        $service = new RuntimeDatabasePrivileges();
        $safe = "GRANT SELECT ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost'";
        foreach ([
            "GRANT ALL PRIVILEGES ON \x60water_test\x60.* TO 'runtime'@'localhost'",
            "GRANT TRIGGER ON \x60water_test\x60.* TO 'runtime'@'localhost'",
            "GRANT DROP ON \x60water_test\x60.* TO 'runtime'@'localhost'",
            "GRANT CREATE ON \x60water_test\x60.* TO 'runtime'@'localhost'",
            "GRANT ALTER ON \x60water_test\x60.* TO 'runtime'@'localhost'",
            "GRANT SELECT ON *.* TO 'runtime'@'localhost'",
            "GRANT SELECT ON \x60water_test\x60.* TO 'runtime'@'localhost'",
            "GRANT SELECT ON \x60water%\x60.* TO 'runtime'@'localhost'",
            "GRANT SELECT ON \x60other\x60.\x60payments\x60 TO 'runtime'@'localhost'",
            "GRANT SELECT ON \x60water_test\x60.\x60payments\x60 TO 'runtime'@'localhost' WITH GRANT OPTION",
            "GRANT \x60admin_role\x60@\x60%\x60 TO 'runtime'@'localhost'",
            "GRANT PROXY ON 'root'@'localhost' TO 'runtime'@'localhost'",
            "GRANT USAGE ON *.* TO 'runtime'@'localhost' IDENTIFIED BY PASSWORD 'private-hash'",
        ] as $bad) {
            $result = $service->evaluate('water_test', [self::USAGE, $safe, $bad]);
            self::assertFalse($result['accepted']);
            self::assertNotEmpty($result['issues']);
            self::assertStringNotContainsString('private-hash', json_encode($result));
        }
        self::assertFalse($service->evaluate('water_test', [self::USAGE])['accepted']);
        self::assertFalse($service->evaluate('water_test', [])['accepted']);
    }
}
