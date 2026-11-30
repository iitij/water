<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/** Common receipt source creation within the existing gate-first transaction.
 * Ordinary cash receipts must belong to an eligible collector; settlement
 * receipts must derive from a pending linked claim/review. The outer writer
 * still owns allocation, ledger, registry, and decision verification.
 * Raw EXECUTE is not independent actor authorization of the whole operation. */
final class FinancialReceiptDocumentRoutine
{
    public const NAME = 'financial_issue_receipt_document';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Receipt routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_mode VARCHAR(16), IN p_review BIGINT UNSIGNED,
             IN p_subscriber BIGINT UNSIGNED, IN p_meter BIGINT UNSIGNED, IN p_invoice BIGINT UNSIGNED,
             IN p_payer BIGINT UNSIGNED, IN p_session BIGINT UNSIGNED, IN p_number VARCHAR(150),
             IN p_minor BIGINT, IN p_date DATE, IN p_method VARCHAR(32), IN p_reference TEXT,
             IN p_notes TEXT, IN p_reason TEXT, IN p_uuid CHAR(36), IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE receipt_id BIGINT UNSIGNED;
                SAVEPOINT water_receipt_document;
                ROLLBACK TO SAVEPOINT water_receipt_document;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_receipt_document;
                        RELEASE SAVEPOINT water_receipt_document;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_subscriber > 0 AND p_payer > 0 AND p_minor BETWEEN 1 AND 999999999999
                        AND p_recorded IS NOT NULL AND p_date IS NOT NULL
                        AND p_date <= DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND REGEXP_LIKE(p_uuid, '^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$', 'c')
                        AND BINARY LEFT(p_number,11) = BINARY CONCAT('REC-', DATE_FORMAT(DATE_ADD(p_recorded, INTERVAL 3 HOUR),'%Y%m'), '-')
                        AND BINARY p_mode IN (BINARY 'cash', BINARY 'claim', BINARY 'late'), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt document request invalid';
                    END IF;
                    SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO locked_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND p_date >= start_on AND p_date < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuance_id FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF locked_scope IS NULL OR locked_period IS NULL OR issuance_id IS NULL
                        OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id = p_subscriber AND deleted_at IS NULL FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_payer FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payments WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE)
                        OR (p_invoice IS NOT NULL AND NOT EXISTS (SELECT 1 FROM invoices
                            WHERE id = p_invoice AND subscriber_id = p_subscriber AND deleted_at IS NULL
                            AND status NOT IN ('draft', 'cancelled') AND meter_id <=> p_meter FOR UPDATE))
                        OR (p_invoice IS NULL AND p_meter IS NOT NULL AND NOT EXISTS (SELECT 1 FROM meters
                            WHERE id = p_meter AND subscriber_id = p_subscriber AND deleted_at IS NULL FOR UPDATE)) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt document destination invalid';
                    END IF;
                    IF BINARY p_mode = BINARY 'cash' THEN
                        IF BINARY p_method <> BINARY 'cash' OR p_review IS NOT NULL
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_payer AND disabled_at IS NULL FOR UPDATE)
                            OR NOT (EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                                WHERE m.model_id = p_payer AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                                    JOIN permissions q ON q.id = rp.permission_id WHERE m.model_id = p_payer
                                    AND HEX(m.model_type) = '__USER_TYPE__' AND BINARY q.name = BINARY 'Create:Payment'
                                    AND BINARY q.guard_name = BINARY 'web' FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id = m.permission_id
                                    WHERE m.model_id = p_payer AND HEX(m.model_type) = '__USER_TYPE__'
                                    AND BINARY q.name = BINARY 'Create:Payment' AND BINARY q.guard_name = BINARY 'web' FOR UPDATE))
                            OR EXISTS (SELECT 1 FROM noncash_collection_claims WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                            OR (p_session IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cash_sessions
                                WHERE id = p_session AND user_id = p_payer AND state = 'open' AND session_date <= p_date FOR UPDATE))
                            OR (p_session IS NULL AND EXISTS (SELECT 1 FROM cash_sessions WHERE user_id = p_payer AND state = 'open' FOR UPDATE)) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt cash source invalid';
                        END IF;
                    ELSEIF BINARY p_mode = BINARY 'claim' THEN
                        IF p_session IS NOT NULL OR p_review IS NOT NULL OR BINARY p_method NOT IN (BINARY 'bank_transfer', BINARY 'check')
                            OR (p_invoice IS NULL AND p_meter IS NOT NULL)
                            OR NOT EXISTS (SELECT 1 FROM noncash_collection_claims
                                WHERE BINARY sync_uuid = BINARY p_uuid AND status = 'pending' AND payment_id IS NULL
                                AND subscriber_id = p_subscriber AND submitted_by = p_payer AND invoice_id <=> p_invoice
                                AND BINARY payment_method = BINARY p_method AND amount_minor = p_minor
                                AND BINARY instrument_reference = BINARY p_reference AND instrument_on <= p_date
                                AND (BINARY notes <=> BINARY p_notes) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt claim source invalid';
                        END IF;
                    ELSE
                        IF p_session IS NOT NULL OR p_review IS NULL OR (p_invoice IS NULL AND p_meter IS NOT NULL)
                            OR NOT EXISTS (SELECT 1 FROM late_receipt_reviews v JOIN cash_sessions c ON c.id = v.cash_session_id
                                WHERE v.id = p_review AND BINARY v.sync_uuid = BINARY p_uuid AND v.status = 'pending'
                                AND v.payment_id IS NULL AND v.subscriber_id = p_subscriber AND v.collector_id = p_payer
                                AND v.invoice_id <=> p_invoice AND BINARY v.payment_method = BINARY p_method
                                AND v.amount * 100 = p_minor AND c.state = 'approved' AND c.user_id = p_payer
                                AND ((BINARY p_method = BINARY 'cash' AND v.payment_date = p_date)
                                    OR (BINARY p_method IN (BINARY 'bank_transfer', BINARY 'check') AND v.payment_date <= p_date))
                                AND BINARY COALESCE(v.reference_number, '') = BINARY COALESCE(p_reference, '')
                                AND BINARY COALESCE(v.reason, '') = BINARY COALESCE(p_reason, '') FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM noncash_collection_claims WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt late source invalid';
                        END IF;
                    END IF;
                    INSERT INTO payments (subscriber_id, meter_id, invoice_id, user_id, cash_session_id, receipt_number,
                        amount, payment_date, payment_method, reference_number, notes, reason, sync_uuid, created_at, updated_at)
                    VALUES (p_subscriber, p_meter, p_invoice, p_payer, p_session, p_number,
                        p_minor / 100.00, p_date, p_method, p_reference, p_notes, p_reason, p_uuid, p_recorded, p_recorded);
                    SET receipt_id = LAST_INSERT_ID();
                    RELEASE SAVEPOINT water_receipt_document;
                    SELECT receipt_id AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace('__USER_TYPE__', strtoupper(bin2hex(\App\Models\User::class)), $sql));
    }

    public function issue(Payment $payment, PaymentService $service, string $mode, ?int $review, int $minor): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if (! $service->allowsReceiptCreation($payment) || $payment->payment_date->toDateString() !== $context['effective_on']) {
            throw new \DomainException('receipt_document_context_invalid');
        }
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',', array_fill(0, 17, '?')).')');
        try {
            $statement->execute([$context['period_id'], $mode, $review, $payment->subscriber_id,
                $payment->meter_id, $payment->invoice_id, $payment->user_id, $payment->cash_session_id,
                $payment->receipt_number, $minor, $payment->payment_date->toDateString(), $payment->payment_method,
                $payment->reference_number, $payment->notes, $payment->reason, $payment->sync_uuid,
                now()->utc()->format('Y-m-d H:i:s')]);
            $id = (int) $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        $actual = Payment::query()->find($id);
        if ($actual === null || \App\Support\AccountMoney::stored($actual) !== $minor
            || $actual->payment_date->toDateString() !== $payment->payment_date->toDateString()) {
            throw new \DomainException('receipt_document_result_mismatch');
        }
        foreach (['subscriber_id', 'meter_id', 'invoice_id', 'user_id', 'cash_session_id'] as $key) {
            if ((int) ($actual->$key ?? 0) !== (int) ($payment->$key ?? 0)) throw new \DomainException('receipt_document_result_mismatch');
        }
        foreach (['receipt_number', 'payment_method', 'reference_number', 'notes', 'reason', 'sync_uuid'] as $key) {
            if ($actual->$key !== $payment->$key) throw new \DomainException('receipt_document_result_mismatch');
        }
        // Keep the exact privately authorized instance: the ledger writer
        // checks that instance after creation. No model save bypass for callers.
        $payment->setRawAttributes($actual->getAttributes(), true);
        $payment->exists = true;
        $payment->wasRecentlyCreated = true;
    }
}
