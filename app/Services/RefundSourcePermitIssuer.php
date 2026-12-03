<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Candidate-only independent issuer; no ordinary runtime connection can issue.
 * The caller must validate the full signed document under locks before issuing.
 * Deployment must isolate this process and its credentials. */
final class RefundSourcePermitIssuer
{
    public function enter(): int
    {
        if (DB::transactionLevel() !== 0) throw new DomainException('refund_source_verifier_context');
        return $this->identity();
    }

    private function identity(): int
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql'
            || config('database.financial_refund_verifier_worker') !== true
            || config('database.financial_http_write_worker') === true
            || config('database.financial_review_worker') === true
            || config('database.financial_close_worker') === true
            || config('database.financial_bank_import_worker') === true
            || config('database.financial_front_read_worker') === true) {
            throw new DomainException('refund_source_verifier_process_required');
        }
        $expected = config('database.financial_refund_verifier_identity');
        $identities = [$expected, config('database.financial_runtime_identity'),
            config('database.financial_review_worker_identity'), config('database.financial_close_worker_identity'),
            config('database.financial_bank_authorizer_identity'), config('database.financial_bank_executor_identity')];
        foreach ($identities as $identity) {
            if (! is_string($identity) || ! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identity)) {
                throw new DomainException('refund_source_verifier_identity_invalid');
            }
        }
        if (count(array_unique(array_map(fn ($v) => explode('@', $v, 2)[0], $identities))) !== count($identities)) {
            throw new DomainException('refund_source_verifier_identity_overlap');
        }
        $pdo = DB::connection()->getPdo();
        $schema = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if (! is_string($schema) || ! preg_match('/\A[A-Za-z0-9_]+\z/', $schema)
            || $pdo->query('SELECT CURRENT_USER()')->fetchColumn() !== $expected
            || ! app(RuntimeDatabasePrivileges::class)->noActiveRoles($pdo->query('SELECT CURRENT_ROLE()')->fetchColumn())
            || $pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() !== '+00:00'
            || (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn() !== 1
            || (int) $pdo->query('SELECT @@SESSION.unique_checks')->fetchColumn() !== 1) {
            throw new DomainException('refund_source_verifier_identity_invalid');
        }
        $escaped = str_replace('_', '\\_', $schema);
        $allowed = [
            'USAGE ON *.*', 'SELECT, LOCK TABLES ON `'.$escaped.'`.*',
            'EXECUTE ON PROCEDURE `'.$schema.'`.`'.FinancialOperationPermit::ISSUE_REFUND_SOURCE.'`',
            'EXECUTE ON PROCEDURE `'.$schema.'`.`'.FinancialTriggerMetadata::ROUTINE.'`',
        ];
        $seen = [];
        foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN) as $grant) {
            if (! preg_match('/\AGRANT (.+) TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/', trim($grant), $match)
                || ! in_array($match[1], $allowed, true)) {
                throw new DomainException('refund_source_verifier_grants_invalid');
            }
            $seen[] = $match[1];
        }
        if (array_diff($allowed, $seen) !== []) throw new DomainException('refund_source_verifier_grants_missing');
        return spl_object_id($pdo);
    }

    public function assertLocked(int $connection): void
    {
        if (DB::transactionLevel() !== 1 || $this->identity() !== $connection || ! DB::connection()->getPdo()->inTransaction()) {
            throw new DomainException('refund_source_verifier_context');
        }
    }

    public function issueLocked(int $connection, int $actor, int $period, string $payload,
        string $operation = 'refund_source_attestation'): string
    {
        $this->assertLocked($connection);
        if ($payload === '' || ! in_array($operation, ['refund_source_attestation', 'refund_batch_approval', 'held_release_activation', CollectionSettlementPermitIssuer::OPERATION, 'cash_receipt', ReceiptVoidPermitIssuer::OPERATION, InvoiceCancellationPermitIssuer::OPERATION, InvoiceIssuePermitIssuer::OPERATION, ReceiptTransferPermitIssuer::OPERATION, BankRefundPermitIssuer::OPERATION, CashRefundPermitIssuer::OPERATION, TreasuryTransferPermitIssuer::DISPATCH, TreasuryTransferPermitIssuer::RECEIVE, TreasuryOpeningFundingPermitIssuer::OPEN, TreasuryOpeningFundingPermitIssuer::FUND, 'cash_handover', 'cash_adjustment', 'held_assign', 'held_authorize', 'held_cancel', 'held_payout', 'held_credit', 'custody_shortage_recovery', 'shortage_propose_recover', 'shortage_propose_loss', 'shortage_approve_loss', 'cash_count', 'cash_review', 'cash_session_decision', 'cash_session_open', 'cash_session_close', 'receipt_void_request', 'receipt_void_reject', 'collection_claim_submit', 'collection_claim_reject', 'collection_late_submit', 'collection_late_reject', 'reading_observation', 'subscriber_birth', 'meter_birth', 'meter_replace', 'held_release_propose', 'held_release_withdraw', 'held_release_decide', 'refund_doc_request', 'refund_doc_close_request', 'refund_doc_propose', 'refund_doc_record_doc', 'refund_doc_review_doc','refund_doc_revise','refund_doc_revise_group'], true)) {
            throw new DomainException('refund_source_verifier_context');
        }
        $ticket = bin2hex(random_bytes(32));
        try {
            $statement = DB::connection()->getPdo()->prepare('CALL '.FinancialOperationPermit::ISSUE_REFUND_SOURCE.'(?,?,?,?,?)');
            try {
                $statement->execute([$ticket, $operation, $actor, $period, hash('sha256', $payload)]);
            } finally {
                $statement->closeCursor();
            }
        } catch (\Throwable) {
            throw new DomainException('refund_source_permit_issue_rejected');
        }
        return $ticket;
    }
}
