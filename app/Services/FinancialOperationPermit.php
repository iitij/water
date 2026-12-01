<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Independent, payload-bound operation authorization primitive.
 *
 * The issuer connection is trusted to authenticate the business actor and
 * authorize the exact canonical request BEFORE issuing. The raw permit is
 * random and must only be delivered to the intended operation executor.
 * Never grant the posting identity EXECUTE on issue/consume themselves.
 * Consume is intended to be called only by a reviewed atomic business
 * procedure, in the same transaction as ALL its financial effects.
 *
 * This staging/QA primitive is not an activation of any business operation.
 */
final class FinancialOperationPermit
{
    public const ISSUE = 'financial_issue_operation_permit';
    public const CONSUME = 'financial_consume_operation_permit';
    public const ISSUE_REFUND_SOURCE = 'financial_issue_refund_source_permit';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Permit installation requires candidate MySQL environment.');
        }
        DB::unprepared("CREATE TABLE financial_operation_permits (
            ticket_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            operation_type VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            period_id BIGINT UNSIGNED NOT NULL,
            fence_epoch BIGINT UNSIGNED NOT NULL,
            period_version BIGINT UNSIGNED NOT NULL,
            payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            expires_at DATETIME(6) NOT NULL,
            consumed_at DATETIME(6) NULL,
            settlement_receipt_id BIGINT UNSIGNED NULL UNIQUE,
            settlement_kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
            settlement_reference VARCHAR(150) NULL,
            settlement_bank_reference VARCHAR(150) NULL,
            settlement_evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            subscriber_birth_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
            subscriber_birth_id BIGINT UNSIGNED NULL,
            subscriber_birth_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            meter_birth_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
            meter_birth_id BIGINT UNSIGNED NULL,
            meter_birth_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL
        ) ENGINE=InnoDB");
        // Initially allow only the selected end-to-end pilot operation.
        // New names must be introduced with their actual atomic procedures.
        $parameters = '(IN p_ticket CHAR(64), IN p_operation VARCHAR(64), IN p_actor BIGINT UNSIGNED,
            IN p_period BIGINT UNSIGNED, IN p_payload_hash CHAR(64))';
        $common = "
            DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
            DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
            DECLARE locked_actor BIGINT UNSIGNED DEFAULT NULL;
            DECLARE scope_epoch BIGINT UNSIGNED DEFAULT NULL;
            DECLARE current_version BIGINT UNSIGNED DEFAULT NULL;
            IF NOT COALESCE(REGEXP_LIKE(p_ticket, '^[0-9a-f]{64}$', 'c')
                AND REGEXP_LIKE(p_payload_hash, '^[0-9a-f]{64}$', 'c')
                AND BINARY p_operation IN (BINARY 'bank_statement_import', BINARY 'bank_statement_match', BINARY 'bank_fee_record')
                AND p_actor > 0 AND p_period > 0, 0) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial permit identity invalid';
            END IF;
            SELECT scope_key, fence_epoch INTO locked_scope, scope_epoch
                FROM financial_scopes WHERE scope_key = 'water' AND mode = 'ACTIVE'
                AND active_freeze_uuid IS NULL AND currency = 'YER' AND timezone = 'Asia/Aden'
                AND calendar_version = 1 FOR UPDATE;
            SELECT id, version INTO locked_period, current_version FROM financial_periods
                WHERE id = p_period AND scope_key = 'water' AND state = 'OPEN'
                AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period
                    AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
            SELECT id INTO locked_actor FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE;
            IF locked_scope IS NULL OR locked_period IS NULL OR locked_actor IS NULL THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial permit destination invalid';
            END IF;
            IF NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                WHERE m.model_id = p_actor AND BINARY m.model_type = BINARY CONVERT(UNHEX('".strtoupper(bin2hex(\App\Models\User::class))."') USING utf8mb4)
                AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                AND NOT (BINARY p_operation = BINARY 'subscriber_birth' AND EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name=BINARY 'web'
                    AND BINARY q.name=BINARY 'Create:Subscriber'
                    AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id AND m.model_id=p_actor
                        AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')
                    OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                        WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')) FOR UPDATE))
                AND NOT (BINARY p_operation = BINARY 'reading_observation' AND EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name=BINARY 'web'
                    AND BINARY q.name=BINARY 'Create:Reading'
                    AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id AND m.model_id=p_actor
                        AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')
                    OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                        WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')) FOR UPDATE))
                AND NOT (BINARY p_operation = BINARY 'invoice_issue' AND EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name=BINARY 'web'
                    AND BINARY q.name=BINARY 'Create:Invoice'
                    AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id AND m.model_id=p_actor
                        AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')
                    OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                        WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')) FOR UPDATE))
                AND NOT (BINARY p_operation = BINARY 'invoice_cancel' AND EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name=BINARY 'web'
                    AND BINARY q.name=BINARY 'Delete:Invoice'
                    AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id AND m.model_id=p_actor
                        AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')
                    OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                        WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')) FOR UPDATE))
                AND NOT (BINARY p_operation IN (BINARY 'receipt_void',BINARY 'receipt_void_request',BINARY 'receipt_void_reject') AND (EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                    WHERE m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."'
                    AND BINARY r.name=BINARY 'admin' AND BINARY r.guard_name=BINARY 'web' FOR UPDATE)
                    OR EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name=BINARY 'web'
                    AND q.name IN ('Void:Payment','void_payment','payments.void.approve','Approve:Payment','approve_payment')
                    AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id AND m.model_id=p_actor
                        AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')
                    OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                        WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')) FOR UPDATE)))
                AND NOT (BINARY p_operation = BINARY 'receipt_transfer' AND
                    (SELECT COUNT(DISTINCT q.name) FROM permissions q WHERE BINARY q.guard_name=BINARY 'web'
                        AND q.name IN ('cash_sessions.approve','payments.void.approve')
                        AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id AND m.model_id=p_actor
                            AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')
                        OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                            WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."'))) = 2)
                AND BINARY p_operation NOT IN (BINARY 'cash_session_open', BINARY 'cash_session_close', BINARY 'collection_claim_submit', BINARY 'collection_claim_reject', BINARY 'collection_late_submit', BINARY 'collection_late_reject')
                AND NOT (BINARY p_operation = BINARY 'cash_session_decision' AND EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name=BINARY 'web'
                    AND q.name IN ('cash_sessions.approve','Approve:CashSession')
                    AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id AND m.model_id=p_actor
                        AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')
                    OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                        WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='".strtoupper(bin2hex(\App\Models\User::class))."')) FOR UPDATE))
                AND NOT (BINARY p_operation = BINARY 'cash_receipt'
                    AND (EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                        JOIN permissions q ON q.id=rp.permission_id WHERE m.model_id=p_actor
                        AND BINARY m.model_type=BINARY CONVERT(UNHEX('".strtoupper(bin2hex(\App\Models\User::class))."') USING utf8mb4)
                        AND BINARY q.name=BINARY 'Create:Payment' AND BINARY q.guard_name=BINARY 'web' FOR UPDATE)
                    OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id=m.permission_id
                        WHERE m.model_id=p_actor
                        AND BINARY m.model_type=BINARY CONVERT(UNHEX('".strtoupper(bin2hex(\App\Models\User::class))."') USING utf8mb4)
                        AND BINARY q.name=BINARY 'Create:Payment' AND BINARY q.guard_name=BINARY 'web' FOR UPDATE))) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial permit actor unauthorized';
            END IF;";
        // Both calls must be made inside an explicit transaction. In
        // autocommit mode the savepoint cannot survive to the next statement.
        $transaction = "
            SAVEPOINT water_operation_permit;
            ROLLBACK TO SAVEPOINT water_operation_permit;
            RELEASE SAVEPOINT water_operation_permit;";
        $bankKinds = "BINARY p_operation IN (BINARY 'bank_statement_import', BINARY 'bank_statement_match', BINARY 'bank_fee_record')";
        $sourceKind = "BINARY p_operation IN (BINARY 'refund_source_attestation', BINARY 'refund_batch_approval', BINARY 'held_release_activation', BINARY 'collection_settlement', BINARY 'cash_receipt', BINARY 'receipt_void', BINARY 'invoice_cancel', BINARY 'invoice_issue', BINARY 'receipt_transfer', BINARY 'bank_refund', BINARY 'cash_refund', BINARY 'treasury_dispatch', BINARY 'treasury_receive', BINARY 'treasury_opening', BINARY 'collector_funding', BINARY 'cash_handover', BINARY 'cash_adjustment', BINARY 'held_assign', BINARY 'held_authorize', BINARY 'held_cancel', BINARY 'held_payout', BINARY 'held_credit', BINARY 'custody_shortage_recovery', BINARY 'shortage_propose_recover', BINARY 'shortage_propose_loss', BINARY 'shortage_approve_loss', BINARY 'cash_count', BINARY 'cash_review', BINARY 'cash_session_decision', BINARY 'cash_session_open', BINARY 'cash_session_close', BINARY 'receipt_void_request', BINARY 'receipt_void_reject', BINARY 'collection_claim_submit', BINARY 'collection_claim_reject', BINARY 'collection_late_submit', BINARY 'collection_late_reject', BINARY 'reading_observation', BINARY 'subscriber_birth', BINARY 'meter_birth', BINARY 'meter_replace', BINARY 'held_release_propose', BINARY 'held_release_withdraw', BINARY 'held_release_decide', BINARY 'refund_doc_request', BINARY 'refund_doc_close_request', BINARY 'refund_doc_propose', BINARY 'refund_doc_record_doc', BINARY 'refund_doc_review_doc', BINARY 'refund_doc_revise', BINARY 'refund_doc_revise_group')";
        $sourceCommon = str_replace($bankKinds, $sourceKind, $common);
        $consumeCommon = str_replace($bankKinds, "({$bankKinds} OR {$sourceKind})", $common);
        DB::unprepared('CREATE PROCEDURE '.self::ISSUE_REFUND_SOURCE.$parameters." MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
            {$sourceCommon}
            {$transaction}
            INSERT INTO financial_operation_permits
                (ticket_hash, operation_type, actor_id, period_id, fence_epoch, period_version, payload_hash, expires_at)
            VALUES (SHA2(p_ticket, 256), p_operation, p_actor, p_period, scope_epoch, current_version,
                p_payload_hash, UTC_TIMESTAMP(6) + INTERVAL 120 SECOND);
            END");
        DB::unprepared('CREATE PROCEDURE '.self::ISSUE.$parameters." MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
            {$common}
            {$transaction}
            INSERT INTO financial_operation_permits
                (ticket_hash, operation_type, actor_id, period_id, fence_epoch, period_version, payload_hash, expires_at)
            VALUES (SHA2(p_ticket, 256), p_operation, p_actor, p_period, scope_epoch, current_version,
                p_payload_hash, UTC_TIMESTAMP(6) + INTERVAL 120 SECOND);
            END");
        DB::unprepared('CREATE PROCEDURE '.self::CONSUME.$parameters." MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
            {$consumeCommon}
            {$transaction}
            UPDATE financial_operation_permits SET consumed_at = UTC_TIMESTAMP(6)
                WHERE ticket_hash = SHA2(p_ticket, 256) AND operation_type = p_operation
                AND actor_id = p_actor AND period_id = p_period
                AND fence_epoch = scope_epoch AND period_version = current_version
                AND payload_hash = p_payload_hash AND consumed_at IS NULL
                AND expires_at >= UTC_TIMESTAMP(6);
            IF ROW_COUNT() <> 1 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial permit missing, expired, used or mismatched';
            END IF;
            END");
    }

    /** Invoke ONLY on the independently authenticated issuer connection.
     * Caller is responsible for full request authorization and validation.
     * The grant boundary prevents this call using the ordinary runtime. */
    public function issue(int $actorId, int $periodId, string $operation, string $canonicalPayload): string
    {
        if (DB::transactionLevel() !== 0 || $canonicalPayload === '') {
            throw new \DomainException('financial_permit_issuer_context_invalid');
        }
        $ticket = bin2hex(random_bytes(32));
        DB::transaction(function () use ($ticket, $actorId, $periodId, $operation, $canonicalPayload): void {
            $statement = DB::connection()->getPdo()->prepare('CALL '.self::ISSUE.'(?, ?, ?, ?, ?)');
            try {
                $statement->execute([$ticket, $operation, $actorId, $periodId, hash('sha256', $canonicalPayload)]);
            } finally {
                $statement->closeCursor();
            }
        });
        return $ticket;
    }
}
