<?php

declare(strict_types=1);

namespace App\Services;

/**
 * One reviewed maximum write surface, grouped by end-to-end financial
 * operations (not individual tables). This is a migration boundary, not
 * authorization to execute a SQL statement and not a completeness claim.
 */
final class FinancialPostingSurface
{
    private const INSERT_FAMILIES = [
        'billing_receipts_allocations' => [
            'subscribers',
            'readings',
            'invoices',
            'invoice_items',
            'invoice_tariff_lines',
            'payments',
            'payment_allocation_revisions',
            'payment_allocations',
            'payment_refunds',
            'payment_account_transfers',
        ],
        'treasury_custody_transfers' => [
            'treasury_accounts',
            'cash_sessions',
            'cash_handovers',
            'custody_shortage_recoveries',
            'cash_session_fundings',
            'treasury_transfers',
            'treasury_transfer_receipts',
            'treasury_postings',
        ],
        'cash_count_adjustments' => [
            'treasury_cash_counts',
            'treasury_cash_count_reviews',
            'treasury_cash_adjustments',
        ],
        'held_cash' => [
            'treasury_held_cash_liabilities',
            'treasury_held_cash_assignments',
            'treasury_held_cash_payout_authorizations',
            'treasury_held_cash_payout_cancellations',
            'treasury_held_cash_payouts',
            'treasury_held_cash_credits',
        ],
        'collection_settlements' => [
            'late_receipt_reviews',
            'treasury_late_cash_receipts',
            'noncash_collection_claims',
            'treasury_bank_collections',
        ],
        'bank_reconciliation' => [
            'bank_statements',
            'bank_statement_lines',
            'bank_statement_matches',
            'treasury_bank_fees',
        ],
        'registry_audit' => [
            'audit_events',
            'financial_posting_operations',
            'financial_posting_events',
        ],
    ];

    // Activity-only mutations are not financial posting operations.
    private const ACTIVITY = [
        'devices' => ['last_seen_at', 'updated_at'],
        'personal_access_tokens' => ['last_used_at', 'updated_at'],
    ];

    public static function insertTables(): array
    {
        return array_merge(...array_values(self::INSERT_FAMILIES));
    }

    /** Classify every observed right, fail closed on unknown/malformed rights.
     * The family map is primary ownership of a table, not an assertion that
     * other operations never touch it. EXECUTE and route coverage need
     * separate proof; zero direct financial DML alone is insufficient.
     */
    public static function classify(array $surface): array
    {
        $families = array_fill_keys(array_keys(self::INSERT_FAMILIES), []);
        $activity = [];
        $unclassified = [];
        $observed = ($surface['observed'] ?? false) === true
            && is_array($surface['writes'] ?? null) && ($surface['issues'] ?? null) === [];
        if ($observed) {
            foreach ($surface['writes'] as $write) {
                if (! is_array($write) || ! is_string($write['table'] ?? null)
                    || ! in_array($write['right'] ?? null, ['INSERT', 'UPDATE', 'DELETE'], true)
                    || ! is_array($write['columns'] ?? null) || $write['columns'] === []
                    || array_filter($write['columns'], static fn ($c) => ! is_string($c)) !== []) {
                    $unclassified[] = ['issue' => 'invalid_write_entry'];
                    continue;
                }
                $table = $write['table'];
                if (isset(self::ACTIVITY[$table]) && $write['right'] === 'UPDATE'
                    && array_diff($write['columns'], self::ACTIVITY[$table]) === []) {
                    $activity[] = $write;
                    continue;
                }
                foreach (self::INSERT_FAMILIES as $family => $tables) {
                    if (in_array($table, $tables, true)) {
                        $families[$family][] = $write;
                        continue 2;
                    }
                }
                $unclassified[] = $write;
            }
        }
        $count = array_sum(array_map('count', $families));
        return ['observed' => $observed, 'families' => $families,
            'financial_direct_rights' => $count, 'activity_rights' => $activity,
            'unclassified' => $unclassified,
            'no_direct_financial_dml' => $observed && $count === 0 && $unclassified === []];
    }
}
