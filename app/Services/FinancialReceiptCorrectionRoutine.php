<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentAccountTransfer;
use Illuminate\Support\Facades\DB;

/** Source-constrained correction documents. The enclosing authenticated
 * writer retains independent evidence, treasury liquidity, ledger,
 * allocation and registry verification. This procedure alone is not
 * authorization to disburse money or to complete a correction. */
final class FinancialReceiptCorrectionRoutine
{
    public const NAME = 'financial_record_receipt_correction';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Receipt correction requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_kind VARCHAR(16), IN p_payment BIGINT UNSIGNED,
             IN p_actor BIGINT UNSIGNED, IN p_destination BIGINT UNSIGNED, IN p_minor BIGINT,
             IN p_reference VARCHAR(150), IN p_method VARCHAR(150), IN p_day DATE,
             IN p_reason LONGTEXT, IN p_evidence TEXT, IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER main: BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuer_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE subscriber_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE collector_value BIGINT UNSIGNED;
                DECLARE session_value BIGINT UNSIGNED;
                DECLARE meter_value BIGINT UNSIGNED;
                DECLARE retired_value BIGINT UNSIGNED;
                DECLARE amount_value DECIMAL(12,2);
                DECLARE date_value DATE;
                DECLARE method_value VARCHAR(32);
                DECLARE prior_value DECIMAL(65,0);
                DECLARE balance_value DECIMAL(65,0);
                DECLARE doc_value BIGINT UNSIGNED;
                DECLARE intent_value JSON DEFAULT NULL;
                DECLARE predecessor_value JSON DEFAULT NULL;
                DECLARE predecessor_bytes TEXT;
                DECLARE group_hash VARCHAR(64);
                DECLARE document_value JSON DEFAULT NULL;
                DECLARE document_bytes TEXT;
                DECLARE digest_value VARCHAR(64);
                DECLARE document_actor BIGINT UNSIGNED;
                DECLARE review_value JSON DEFAULT NULL;
                DECLARE review_id BIGINT UNSIGNED;
                DECLARE review_bytes TEXT;
                DECLARE statement_bytes TEXT;
                DECLARE source_issuer VARCHAR(64);
                DECLARE source_reference VARCHAR(150);
                DECLARE source_signature VARCHAR(88);
                DECLARE source_key VARCHAR(64);
                DECLARE batch_binding JSON;
                DECLARE batch_ids JSON;
                DECLARE batch_item JSON;
                DECLARE batch_uuid VARCHAR(36);
                DECLARE batch_proposal BIGINT UNSIGNED;
                DECLARE batch_attestation BIGINT UNSIGNED;
                DECLARE batch_minor BIGINT;
                DECLARE batch_posting BOOLEAN;
                DECLARE batch_count INT;
                DECLARE batch_index INT DEFAULT 0;
                DECLARE batch_total DECIMAL(65,0) DEFAULT 0;
                DECLARE batch_posted DECIMAL(65,0) DEFAULT 0;
                DECLARE batch_recorded BIGINT;
                DECLARE batch_observed BIGINT;
                DECLARE batch_seen JSON;
                DECLARE batch_valid BIGINT;
                DECLARE transfer_from BIGINT UNSIGNED;
                DECLARE transfer_to BIGINT UNSIGNED;
                DECLARE transfer_payment BIGINT UNSIGNED;
                DECLARE transfer_out BIGINT UNSIGNED;
                DECLARE transfer_in BIGINT UNSIGNED;
                DECLARE transfer_from_balance DECIMAL(65,0);
                DECLARE transfer_to_balance DECIMAL(65,0);
                DECLARE transfer_reason TEXT;
                DECLARE transfer_evidence TEXT;
                DECLARE cash_restore DECIMAL(65,0) DEFAULT 0;
                DECLARE cash_liquidity JSON;
                DECLARE cash_margins JSON;
                DECLARE cash_watermark JSON;
                DECLARE refund_operation VARCHAR(32);
                DECLARE batch_state JSON;
                DECLARE batch_start_revision BIGINT UNSIGNED DEFAULT 0;
                DECLARE batch_receipt BIGINT UNSIGNED;
                DECLARE batch_requester BIGINT UNSIGNED;
                DECLARE batch_reference VARCHAR(150);
                DECLARE batch_reason TEXT;
                DECLARE batch_evidence TEXT;
                DECLARE batch_revisions JSON DEFAULT NULL;
                DECLARE incident_binding JSON DEFAULT NULL;
                DECLARE incident_member JSON DEFAULT NULL;
                DECLARE incident_index INT DEFAULT 0;
                DECLARE incident_reviewer BIGINT UNSIGNED;
                DECLARE incident_account BIGINT UNSIGNED;
                DECLARE incident_proposal BIGINT UNSIGNED;
                DECLARE incident_attestation BIGINT UNSIGNED;
                DECLARE refund_uuid VARCHAR(36);
                DECLARE refund_posting BIGINT UNSIGNED;
                DECLARE refund_channel VARCHAR(16);
                DECLARE refund_ledger_hash CHAR(64);
                DECLARE refund_audit JSON;
                DECLARE transfer_document JSON;
                DECLARE transfer_source_uuid VARCHAR(36);
                DECLARE transfer_original BIGINT UNSIGNED;
                DECLARE transfer_number VARCHAR(150);
                DECLARE transfer_account BIGINT UNSIGNED;
                DECLARE transfer_pass INT DEFAULT 0;
                DECLARE transfer_allocation LONGTEXT;
                DECLARE transfer_hash CHAR(64);
                DECLARE transfer_revision_from BIGINT UNSIGNED DEFAULT NULL;
                DECLARE transfer_revision_to BIGINT UNSIGNED DEFAULT NULL;
                DECLARE transfer_invoice BIGINT UNSIGNED;
                DECLARE transfer_next_invoice BIGINT UNSIGNED;
                DECLARE transfer_epoch BIGINT UNSIGNED;
                DECLARE transfer_version BIGINT UNSIGNED;
                DECLARE transfer_out_bytes LONGTEXT;
                DECLARE transfer_in_bytes LONGTEXT;
                DECLARE transfer_out_leg LONGTEXT;
                DECLARE transfer_in_leg LONGTEXT;
                DECLARE transfer_registry LONGTEXT;
                DECLARE transfer_minor BIGINT;
                DECLARE source_ticket VARCHAR(64);
                DECLARE source_payload TEXT;
                DECLARE document_ticket VARCHAR(64);
                DECLARE document_payload LONGTEXT;
                DECLARE document_authority JSON;
                DECLARE document_epoch BIGINT UNSIGNED;
                DECLARE document_version BIGINT UNSIGNED;
                DECLARE revision_group BOOLEAN DEFAULT FALSE;
                DECLARE revision_members JSON;
                DECLARE revision_member JSON;
                DECLARE revision_index INT DEFAULT 0;
                DECLARE revision_size INT;
                DECLARE revision_account BIGINT UNSIGNED;
                SAVEPOINT water_receipt_correction;
                ROLLBACK TO SAVEPOINT water_receipt_correction;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_receipt_correction;
                        RELEASE SAVEPOINT water_receipt_correction;
                        RESIGNAL;
                    END;
                    -- A syntactically valid signature and a caller-provided key
                    -- are not independent proof of a trusted Ed25519 signature.
                    -- Fail closed until an isolated verifier issues a payload-bound permit.
                    IF BINARY p_kind = BINARY 'approve_batch' THEN
                        IF NOT COALESCE(JSON_VALID(p_reason),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Independent signed refund verification required';
                        END IF;
                        SET source_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.permit'));
                        SET source_payload=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.payload'));
                        IF NOT COALESCE(JSON_LENGTH(p_reason)=2 AND REGEXP_LIKE(source_ticket,'^[0-9a-f]{64}$','c')
                            AND JSON_VALID(source_payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Independent signed refund verification required';
                        END IF;
                        IF NOT COALESCE(JSON_TYPE(source_payload)='ARRAY' AND JSON_LENGTH(source_payload) IN (5,6)
                            AND JSON_EXTRACT(source_payload,'$[0]')=p_destination
                            AND JSON_EXTRACT(source_payload,'$[1]')=p_payment
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[2]'))=BINARY CAST(p_day AS CHAR)
                            AND JSON_TYPE(JSON_EXTRACT(source_payload,'$[3]'))='STRING'
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[4]'))=BINARY p_evidence,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Signed refund batch permit payload mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(source_ticket,'refund_batch_approval',p_actor,p_period,SHA2(source_payload,256));
                        SET p_reason=JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[3]'));
                    END IF;
                    IF BINARY p_kind = BINARY 'attest_source' THEN
                        IF NOT COALESCE(JSON_VALID(p_reason),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Independent signed refund verification required';
                        END IF;
                        SET source_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.permit'));
                        SET source_payload=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.payload'));
                        IF NOT COALESCE(JSON_LENGTH(p_reason)=2 AND REGEXP_LIKE(source_ticket,'^[0-9a-f]{64}$','c')
                            AND JSON_VALID(source_payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Independent signed refund verification required';
                        END IF;
                        IF NOT COALESCE(JSON_TYPE(source_payload)='ARRAY' AND JSON_LENGTH(source_payload)=8
                            AND JSON_EXTRACT(source_payload,'$[0]')=p_payment
                            AND JSON_EXTRACT(source_payload,'$[1]')=p_destination
                            AND JSON_EXTRACT(source_payload,'$[2]')=p_minor
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[3]'))=BINARY p_reference
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[4]'))=BINARY p_method
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[5]'))=BINARY CAST(p_day AS CHAR)
                            AND JSON_TYPE(JSON_EXTRACT(source_payload,'$[6]'))='STRING'
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[7]'))=BINARY p_evidence,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Signed refund permit payload mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(source_ticket,'refund_source_attestation',p_actor,p_period,SHA2(source_payload,256));
                        SET p_reason=JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[6]'));
                    END IF;
                    IF BINARY p_kind=BINARY 'refund' AND
                        (BINARY p_method=BINARY 'bank_transfer' OR (BINARY p_method=BINARY 'treasury_cash' AND p_destination IS NOT NULL)) THEN
                        SET refund_operation=IF(BINARY p_method=BINARY 'bank_transfer','bank_refund','cash_refund');
                        IF NOT COALESCE(JSON_VALID(p_reason),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank refund requires atomic operation';
                        END IF;
                        SET source_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.permit'));
                        SET source_payload=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.payload'));
                        IF NOT COALESCE(JSON_LENGTH(p_reason)=2 AND REGEXP_LIKE(source_ticket,'^[0-9a-f]{64}$','c')
                            AND JSON_VALID(source_payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank refund independent permit mismatch';
                        END IF;
                        SET refund_audit=CAST(source_payload AS JSON);
                        SET refund_uuid=JSON_UNQUOTE(JSON_EXTRACT(refund_audit,'$.operation_uuid'));
                        SET p_reason=JSON_UNQUOTE(JSON_EXTRACT(refund_audit,'$.reason'));
                        IF NOT COALESCE(REGEXP_LIKE(refund_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c'),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank refund independent permit mismatch';
                        END IF;
                    END IF;
                    IF BINARY p_kind=BINARY 'refund' AND BINARY p_method=BINARY 'treasury_cash' AND p_destination IS NULL THEN
                        IF NOT COALESCE(JSON_VALID(p_reason),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ordinary cash refund requires atomic operation';
                        END IF;
                        SET source_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.permit'));
                        SET source_payload=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.payload'));
                        SET refund_uuid=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.uuid'));
                        IF NOT COALESCE(JSON_LENGTH(p_reason)=4 AND REGEXP_LIKE(source_ticket,'^[0-9a-f]{64}$','c')
                            AND JSON_VALID(source_payload) AND REGEXP_LIKE(refund_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c'),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Signed incident posting permit required';
                        END IF;
                        SET p_reason=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.reason'));
                        IF NOT COALESCE(JSON_TYPE(source_payload)='ARRAY' AND JSON_LENGTH(source_payload)=5
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[2]'))=BINARY CAST(p_day AS CHAR)
                            AND JSON_VALID(JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[3]'))),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Signed incident posting permit required';
                        END IF;
                        SET incident_binding=JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$[3]'));
                        SET incident_binding=JSON_UNQUOTE(JSON_EXTRACT(incident_binding,'$.binding'));
                        SET incident_reviewer=JSON_EXTRACT(incident_binding,'$.reviewer_id');
                        SET incident_account=JSON_EXTRACT(incident_binding,'$.account_id');
                        IF NOT COALESCE(JSON_TYPE(JSON_EXTRACT(incident_binding,'$.sources'))='ARRAY'
                            AND JSON_LENGTH(JSON_EXTRACT(incident_binding,'$.sources')) BETWEEN 1 AND 50
                            AND incident_account=JSON_EXTRACT(source_payload,'$[0]')
                            AND JSON_EXTRACT(incident_binding,'$.count_id')=JSON_EXTRACT(source_payload,'$[1]')
                            AND incident_reviewer<>p_actor,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Signed incident posting permit required';
                        END IF;
                        WHILE incident_index<JSON_LENGTH(JSON_EXTRACT(incident_binding,'$.sources')) DO
                            SET incident_member=JSON_EXTRACT(incident_binding,CONCAT('$.sources[',incident_index,']'));
                            IF BINARY JSON_UNQUOTE(JSON_EXTRACT(incident_member,'$.operation_uuid'))=BINARY refund_uuid
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(incident_member,'$.classification'))=BINARY 'posting_required'
                                AND JSON_EXTRACT(incident_member,'$.claimed_minor')=p_minor THEN
                                SET incident_proposal=JSON_EXTRACT(incident_member,'$.proposal_id');
                                SET incident_attestation=JSON_EXTRACT(incident_member,'$.attestation_id');
                            END IF;
                            SET incident_index=incident_index+1;
                        END WHILE;
                        IF incident_proposal IS NULL OR incident_attestation IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Signed incident posting member invalid';
                        END IF;
                    END IF;
                    IF BINARY p_kind=BINARY 'transfer' THEN
                        IF NOT COALESCE(JSON_VALID(p_reason),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt transfer independent permit mismatch';
                        END IF;
                        SET source_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.permit'));
                        SET source_payload=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.payload'));
                        IF NOT COALESCE(JSON_LENGTH(p_reason)=2 AND REGEXP_LIKE(source_ticket,'^[0-9a-f]{64}$','c')
                            AND JSON_VALID(source_payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt transfer independent permit mismatch';
                        END IF;
                        SET transfer_document=CAST(source_payload AS JSON);
                        SET p_reason=JSON_UNQUOTE(JSON_EXTRACT(transfer_document,'$.reason'));
                    END IF;
                    IF BINARY p_kind IN (BINARY 'request',BINARY 'close_request',BINARY 'propose',BINARY 'record_doc',BINARY 'review_doc',BINARY 'revise',BINARY 'revise_group') THEN
                        IF NOT COALESCE(JSON_VALID(p_reason) AND JSON_LENGTH(p_reason)=2,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document independent permit required';
                        END IF;
                        SET document_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.permit'));
                        SET document_payload=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.payload'));
                        IF NOT COALESCE(REGEXP_LIKE(document_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(document_payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document independent permit required';
                        END IF;
                        SET document_authority=CAST(document_payload AS JSON);
                        SET p_reason=JSON_UNQUOTE(JSON_EXTRACT(document_authority,'$.binding'));
                    END IF;
                    IF NOT COALESCE(p_payment > 0 AND p_actor > 0 AND p_recorded IS NOT NULL
                        AND p_day IS NOT NULL AND p_day <= DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND ((BINARY p_kind IN (BINARY 'revise',BINARY 'record_doc',BINARY 'review_doc',BINARY 'attest_source',BINARY 'approve_batch') AND JSON_VALID(p_reason)) OR (BINARY p_kind NOT IN (BINARY 'revise',BINARY 'record_doc',BINARY 'review_doc',BINARY 'attest_source',BINARY 'approve_batch') AND CHAR_LENGTH(TRIM(p_reason)) BETWEEN 10 AND 1000))
                        AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 10 AND 2000
                        AND BINARY p_kind IN (BINARY 'refund', BINARY 'transfer', BINARY 'request', BINARY 'prove_refund', BINARY 'close_request', BINARY 'propose', BINARY 'revise', BINARY 'revise_group', BINARY 'record_doc', BINARY 'review_doc', BINARY 'attest_source', BINARY 'approve_batch', BINARY 'prove_transfer'), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt correction request invalid';
                    END IF;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO period_value FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND p_day >= start_on AND p_day < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuer_value FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF BINARY p_kind IN (BINARY 'request',BINARY 'close_request',BINARY 'propose',BINARY 'record_doc',BINARY 'review_doc',BINARY 'revise',BINARY 'revise_group') THEN
                        SELECT fence_epoch INTO document_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO document_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                        IF NOT COALESCE(JSON_LENGTH(document_authority)=11 AND JSON_CONTAINS(document_authority,JSON_OBJECT(
                            'operation',CONCAT('refund_doc_',p_kind),'scope','water','currency','YER','actor_id',p_actor,
                            'period_id',p_period,'period_version',document_version,'fence_epoch',document_epoch,
                            'effective_on',CAST(p_day AS CHAR),'target_id',p_payment)),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document permit mismatch';
                        END IF;
                    END IF;
                    IF BINARY p_kind=BINARY 'prove_transfer' THEN
                        IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                            OR NOT COALESCE(p_destination IS NULL AND p_minor IS NULL AND p_method IS NULL
                                AND REGEXP_LIKE(p_reference,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                                AND p_day=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR)),0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events WHERE BINARY event=BINARY 'payment.account_transferred'
                                AND BINARY entity_id=BINARY CAST(p_payment AS CHAR) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Transfer proof authority invalid';
                        END IF;
                        SELECT d.from_subscriber_id,d.to_subscriber_id,d.payment_id,d.amount,d.reason,d.evidence,t.id,u.id
                            INTO transfer_from,transfer_to,transfer_payment,amount_value,transfer_reason,transfer_evidence,transfer_out,transfer_in
                            FROM payment_account_transfers d JOIN payments p ON p.id=d.payment_id AND p.subscriber_id=d.from_subscriber_id
                            JOIN transactions t ON t.reference_id=p.id AND HEX(t.reference_type)='__PAYMENT_TYPE__'
                                AND t.type='payment_reversal' AND t.deleted_at IS NULL AND t.subscriber_id=d.from_subscriber_id AND t.amount=-d.amount
                            JOIN transactions u ON u.reference_id=d.id AND HEX(u.reference_type)='__TRANSFER_TYPE__'
                                AND u.type='payment_transfer_in' AND u.deleted_at IS NULL AND u.subscriber_id=d.to_subscriber_id AND u.amount=d.amount
                            JOIN financial_posting_operations o ON BINARY o.operation_uuid=BINARY p_reference AND o.scope_key='water'
                                AND o.period_id=p_period AND o.effective_on=p_day
                            JOIN financial_posting_events e ON BINARY e.operation_uuid=BINARY o.operation_uuid AND e.scope_key='water'
                                AND e.source_type='ledger_transaction' AND e.leg='subscriber'
                                AND BINARY e.source_id=BINARY CAST(t.id AS CHAR) AND e.amount_minor=-d.amount*100 AND e.currency='YER'
                            JOIN financial_posting_events f ON BINARY f.operation_uuid=BINARY o.operation_uuid AND f.scope_key='water'
                                AND f.source_type='ledger_transaction' AND f.leg='subscriber'
                                AND BINARY f.source_id=BINARY CAST(u.id AS CHAR) AND f.amount_minor=d.amount*100 AND f.currency='YER'
                            WHERE d.id=p_payment AND d.approved_by=p_actor AND d.from_subscriber_id<>d.to_subscriber_id
                                AND d.amount=p.amount AND d.amount>0 AND p.deleted_at IS NULL
                                AND (p.user_id IS NULL OR p.user_id<>p_actor)
                                AND DATE(DATE_ADD(d.created_at,INTERVAL 3 HOUR))=p_day
                                AND NOT EXISTS (SELECT 1 FROM cash_sessions x WHERE x.id=p.cash_session_id AND x.user_id=p_actor)
                                AND NOT EXISTS (SELECT 1 FROM financial_posting_events x WHERE BINARY x.operation_uuid=BINARY o.operation_uuid
                                    AND x.id NOT IN (e.id,f.id)) FOR UPDATE;
                        IF transfer_from IS NULL OR transfer_to IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Transfer proof source invalid';
                        END IF;
                        SELECT COALESCE(SUM(amount*100),0) INTO transfer_from_balance FROM transactions
                            WHERE subscriber_id=transfer_from AND deleted_at IS NULL FOR UPDATE;
                        SELECT COALESCE(SUM(amount*100),0) INTO transfer_to_balance FROM transactions
                            WHERE subscriber_id=transfer_to AND deleted_at IS NULL FOR UPDATE;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'payment.account_transferred',CONVERT(UNHEX('__TRANSFER_TYPE__') USING utf8mb4),CAST(p_payment AS CHAR),
                            JSON_OBJECT('from',CAST((transfer_from_balance+amount_value*100)/100 AS DECIMAL(65,2)),
                                'to',CAST((transfer_to_balance-amount_value*100)/100 AS DECIMAL(65,2)),
                                'from_minor',CAST(transfer_from_balance+amount_value*100 AS SIGNED),'to_minor',CAST(transfer_to_balance-amount_value*100 AS SIGNED)),
                            JSON_OBJECT('from',CAST(transfer_from_balance/100 AS DECIMAL(65,2)),
                                'to',CAST(transfer_to_balance/100 AS DECIMAL(65,2)),
                                'from_minor',CAST(transfer_from_balance AS SIGNED),'to_minor',CAST(transfer_to_balance AS SIGNED),
                                'payment_id',CAST(transfer_payment AS SIGNED),'from_subscriber_id',CAST(transfer_from AS SIGNED),
                                'to_subscriber_id',CAST(transfer_to AS SIGNED),'amount',CAST(amount_value AS CHAR),
                                'reason',transfer_reason,'evidence',transfer_evidence,'out_transaction_id',CAST(transfer_out AS SIGNED),
                                'in_transaction_id',CAST(transfer_in AS SIGNED),'cash_movement',JSON_EXTRACT('false','$')),
                            'api',p_recorded,p_recorded,p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS id;
                        LEAVE main;
                    END IF;
                    IF BINARY p_kind=BINARY 'approve_batch' THEN
                        SET statement_bytes=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.binding'));
                        SET predecessor_bytes=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.ids'));
                        IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                            OR NOT COALESCE(JSON_LENGTH(p_reason)=2 AND JSON_VALID(statement_bytes)
                                AND JSON_VALID(predecessor_bytes) AND p_destination>0 AND p_minor IS NULL
                                AND BINARY p_reference=BINARY 'signed settlement' AND p_method IS NULL
                                AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 20 AND 2000
                                AND p_day=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR)),0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE
                                (a.event='financial.completed_cash_refund_batch_approved' AND BINARY a.entity_id=BINARY CAST(p_payment AS CHAR))
                                OR (a.event='financial.completed_cash_refund_resolution_approved' AND JSON_EXTRACT(a.`after`,'$.count_id')=p_payment) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch authority invalid';
                        END IF;
                        SET batch_binding=CAST(statement_bytes AS JSON);
                        SET batch_ids=CAST(predecessor_bytes AS JSON);
                        SET batch_count=JSON_LENGTH(JSON_EXTRACT(batch_binding,'$.sources'));
                        SET batch_seen=JSON_OBJECT();
                        IF NOT COALESCE(JSON_LENGTH(batch_binding)=10 AND JSON_TYPE(batch_ids)='OBJECT'
                            AND JSON_TYPE(JSON_EXTRACT(batch_binding,'$.sources'))='ARRAY'
                            AND batch_count BETWEEN 1 AND 50 AND JSON_LENGTH(batch_ids)=batch_count
                            AND JSON_EXTRACT(batch_binding,'$.version')=1
                            AND JSON_EXTRACT(batch_binding,'$.reviewer_id')=p_actor
                            AND JSON_EXTRACT(batch_binding,'$.account_id')=p_destination
                            AND JSON_EXTRACT(batch_binding,'$.count_id')=p_payment
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(batch_binding,'$.effective_on'))=BINARY CAST(p_day AS CHAR),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch binding invalid';
                        END IF;
                        SET batch_state=JSON_EXTRACT(source_payload,'$[5]');
                        IF NOT COALESCE(JSON_TYPE(batch_state)='OBJECT'
                            AND JSON_TYPE(JSON_EXTRACT(batch_state,'$.margins'))='OBJECT'
                            AND BINARY CAST(JSON_EXTRACT(batch_state,'$.watermark') AS CHAR)=BINARY CAST(__CASH_WATERMARK__ AS CHAR),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch source state stale';
                        END IF;
                        SELECT COALESCE(MAX(id),0) INTO batch_start_revision FROM payment_allocation_revisions FOR UPDATE;
                        SELECT c.recorded_minor,c.counted_minor INTO batch_recorded,batch_observed
                            FROM treasury_cash_counts c JOIN treasury_cash_count_reviews v ON v.treasury_cash_count_id=c.id AND v.accepted=1
                            JOIN treasury_accounts a ON a.id=c.treasury_account_id AND a.channel='cash'
                            WHERE c.id=p_payment AND a.id=p_destination AND DATE(c.observed_at)=p_day
                            AND c.counted_by<>v.reviewed_by AND p_actor NOT IN(c.counted_by,v.reviewed_by)
                            AND NOT EXISTS (SELECT 1 FROM treasury_cash_counts n WHERE n.treasury_account_id=a.id AND n.id>c.id)
                            AND NOT EXISTS (SELECT 1 FROM treasury_cash_adjustments x WHERE x.treasury_cash_count_id=c.id) FOR UPDATE;
                        IF batch_recorded IS NULL OR batch_observed IS NULL
                            OR NOT COALESCE(JSON_EXTRACT(batch_binding,'$.recorded_balance_minor')=batch_recorded
                                AND JSON_EXTRACT(batch_binding,'$.observed_balance_minor')=batch_observed,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch count invalid';
                        END IF;
                        IF NOT COALESCE((SELECT opening_minor FROM treasury_accounts WHERE id=p_destination FOR UPDATE)
                            +(SELECT COALESCE(SUM(amount_minor),0) FROM treasury_postings WHERE treasury_account_id=p_destination FOR UPDATE)=batch_recorded,0)
                            OR EXISTS (SELECT 1 FROM treasury_postings WHERE treasury_account_id=p_destination AND effective_on>p_day FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM payment_refunds r WHERE r.method='treasury_cash'
                                AND NOT EXISTS (SELECT 1 FROM treasury_postings x WHERE x.payment_refund_id=r.id AND x.kind='payment_refund') FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch recorded liquidity stale';
                        END IF;
                        WHILE batch_index<batch_count DO
                            SET batch_item=JSON_EXTRACT(batch_binding,CONCAT('$.sources[',batch_index,']'));
                            SET batch_uuid=JSON_UNQUOTE(JSON_EXTRACT(batch_item,'$.operation_uuid'));
                            SET batch_proposal=JSON_EXTRACT(batch_item,'$.proposal_id');
                            SET batch_attestation=JSON_EXTRACT(batch_item,'$.attestation_id');
                            SET batch_minor=JSON_EXTRACT(batch_item,'$.claimed_minor');
                            SET batch_posting=BINARY JSON_UNQUOTE(JSON_EXTRACT(batch_item,'$.classification'))=BINARY 'posting_required';
                            IF NOT COALESCE(JSON_LENGTH(batch_item)=9 AND REGEXP_LIKE(batch_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                                AND batch_proposal>0 AND batch_attestation>0 AND batch_minor>0
                                AND JSON_EXTRACT(batch_ids,CONCAT('$."',batch_uuid,'"'))=batch_proposal
                                AND JSON_CONTAINS_PATH(batch_seen,'one',CONCAT('$."',batch_uuid,'"'))=0,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch member invalid';
                            END IF;
                            SET batch_seen=JSON_SET(batch_seen,CONCAT('$."',batch_uuid,'"'),batch_proposal);
                            SELECT COUNT(*) INTO batch_valid FROM audit_events z
                                JOIN audit_events q ON q.id=JSON_EXTRACT(z.`after`,'$.request_id')
                                    AND q.event='financial.completed_cash_refund_requested' AND BINARY q.entity_id=BINARY batch_uuid
                                JOIN audit_events d ON d.id=JSON_EXTRACT(z.`after`,'$.decision_id')
                                    AND d.event='financial.completed_cash_refund_closed' AND BINARY d.entity_id=BINARY batch_uuid
                                    AND JSON_EXTRACT(d.`after`,'$.request_id')=q.id
                                JOIN payments p ON p.id=JSON_EXTRACT(q.`after`,'$.payment_id')
                                JOIN audit_events t ON t.id=batch_attestation AND t.event='financial.completed_cash_refund_source_attested'
                                    AND JSON_EXTRACT(t.`after`,'$.proposal_id')=z.id
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(t.`after`,'$.operation_uuid'))=BINARY batch_uuid
                                JOIN audit_events b ON b.id=JSON_EXTRACT(t.`after`,'$.document_id') AND b.event='financial.completed_cash_refund_document_recorded'
                                    AND JSON_EXTRACT(b.`after`,'$.proposal_id')=z.id
                                JOIN audit_events r ON r.id=JSON_EXTRACT(t.`after`,'$.byte_review_id') AND r.event='financial.completed_cash_refund_document_reviewed'
                                    AND JSON_EXTRACT(r.`after`,'$.document_id')=b.id
                                WHERE z.id=batch_proposal AND z.event IN ('financial.completed_cash_refund_resolution_proposed','financial.completed_cash_refund_resolution_revised')
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(z.`after`,'$.operation_uuid'))=BINARY batch_uuid
                                    AND JSON_EXTRACT(z.`after`,'$.count_id')=p_payment
                                    AND JSON_EXTRACT(q.`after`,'$.account_id')=p_destination
                                    AND CAST(JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.amount')) AS DECIMAL(14,2))*100=batch_minor
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(z.`after`,'$.classification'))=BINARY JSON_UNQUOTE(JSON_EXTRACT(batch_item,'$.classification'))
                                    AND JSON_UNQUOTE(JSON_EXTRACT(z.`after`,'$.classification')) IN ('posting_required','no_disbursement','cash_returned')
                                    AND JSON_EXTRACT(t.`after`,'$.trusted_signature_verified')=JSON_EXTRACT('true','$')
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(t.`after`,'$.public_key_sha256'))=BINARY SHA2(FROM_BASE64(JSON_UNQUOTE(JSON_EXTRACT(batch_item,'$.verified_public_key'))),256)
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(t.`after`,'$.public_key_sha256'))=BINARY JSON_UNQUOTE(JSON_EXTRACT(batch_item,'$.public_key_sha256'))
                                    AND t.id>r.id AND r.id>b.id AND b.id>z.id
                                    AND p_actor NOT IN(q.actor_user_id,d.actor_user_id,z.actor_user_id,p.user_id,t.actor_user_id,b.actor_user_id,r.actor_user_id)
                                    AND NOT EXISTS (SELECT 1 FROM cash_sessions x WHERE x.id=p.cash_session_id AND x.user_id=p_actor)
                                    AND NOT EXISTS (SELECT 1 FROM audit_events h WHERE h.event IN ('financial.completed_cash_refund_resolution_proposed','financial.completed_cash_refund_resolution_revised')
                                        AND BINARY JSON_UNQUOTE(JSON_EXTRACT(h.`after`,'$.operation_uuid'))=BINARY batch_uuid AND (h.id>z.id OR h.actor_user_id=p_actor))
                                    AND NOT EXISTS (SELECT 1 FROM audit_events h WHERE h.event='financial.completed_cash_refund_resolution_approved'
                                        AND BINARY h.entity_id=BINARY batch_uuid) FOR UPDATE;
                            IF batch_valid<>1 THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch member source invalid';
                            END IF;
                            IF batch_posting THEN
                                SET batch_receipt=NULL;
                                SET subscriber_value=NULL;
                                SET transfer_hash=NULL;
                                SET transfer_revision_from=NULL;
                                SELECT p.id,q.actor_user_id,p.subscriber_id,p.user_id,p.cash_session_id,p.meter_id,p.retired_meter_id,p.amount,p.payment_date,p.payment_method,
                                    JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reference')),
                                    JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reason')),
                                    JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.evidence'))
                                    INTO batch_receipt,batch_requester,subscriber_value,collector_value,session_value,meter_value,retired_value,amount_value,date_value,method_value,
                                        batch_reference,batch_reason,batch_evidence
                                    FROM audit_events z JOIN audit_events q ON q.id=JSON_EXTRACT(z.`after`,'$.request_id')
                                    JOIN payments p ON p.id=JSON_EXTRACT(q.`after`,'$.payment_id')
                                    WHERE z.id=batch_proposal AND p.deleted_at IS NULL AND p.voided_at IS NULL AND p.void_requested_at IS NULL
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.date'))=BINARY CAST(p_day AS CHAR) FOR UPDATE;
                                IF batch_receipt IS NULL OR subscriber_value IS NULL OR batch_requester=collector_value OR batch_requester=p_actor
                                    OR batch_minor>999999999999 OR batch_minor<=0 OR p_day<date_value
                                    OR NOT COALESCE(CHAR_LENGTH(TRIM(batch_reference)) BETWEEN 3 AND 150
                                        AND CHAR_LENGTH(TRIM(batch_reason)) BETWEEN 10 AND 1000
                                        AND CHAR_LENGTH(TRIM(batch_evidence)) BETWEEN 10 AND 2000,0)
                                    OR NOT EXISTS (SELECT 1 FROM users u JOIN model_has_roles m ON m.model_id=u.id
                                        JOIN roles r ON r.id=m.role_id WHERE u.id=batch_requester AND u.disabled_at IS NULL
                                        AND HEX(m.model_type)='__USER_TYPE__' AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web' FOR UPDATE)
                                    OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id=subscriber_value AND deleted_at IS NULL FOR UPDATE)
                                    OR (session_value IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cash_sessions WHERE id=session_value
                                        AND state='approved' AND user_id<>batch_requester FOR UPDATE))
                                    OR EXISTS (SELECT 1 FROM closed_cash_corrections WHERE duplicate_of_id=batch_receipt FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM payment_account_transfers WHERE payment_id=batch_receipt FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type)='__PAYMENT_TYPE__'
                                        AND reference_id=batch_receipt AND type='payment_reversal' FOR UPDATE)
                                    OR NOT EXISTS (SELECT 1 FROM transactions t JOIN financial_posting_events e
                                        ON e.source_type='ledger_transaction' AND e.leg='subscriber' AND e.scope_key='water'
                                        AND BINARY e.source_id=BINARY CAST(t.id AS CHAR)
                                        WHERE HEX(t.reference_type)='__PAYMENT_TYPE__' AND t.reference_id=batch_receipt
                                        AND t.type='payment' AND t.deleted_at IS NULL AND t.subscriber_id=subscriber_value
                                        AND t.meter_id<=>meter_value AND t.retired_meter_id<=>retired_value
                                        AND t.amount=amount_value AND e.amount_minor=amount_value*100 FOR UPDATE)
                                    OR (method_value IN ('check','bank_transfer') AND NOT EXISTS (
                                        SELECT 1 FROM treasury_bank_collections c JOIN treasury_postings t ON t.treasury_bank_collection_id=c.id
                                        JOIN financial_posting_events e ON e.source_type='treasury_posting' AND e.scope_key='water'
                                            AND BINARY e.source_id=BINARY CAST(t.id AS CHAR)
                                        WHERE c.payment_id=batch_receipt AND t.kind='bank_collection' AND t.amount_minor=amount_value*100 FOR UPDATE))
                                    OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference=BINARY batch_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference=BINARY batch_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference=BINARY batch_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY batch_uuid FOR UPDATE)
                                    OR NOT EXISTS (SELECT 1 FROM held_cash_active_releases WHERE treasury_account_id=p_destination FOR UPDATE)
                                    OR NOT EXISTS (SELECT 1 FROM financial_posting_events WHERE scope_key='water' AND source_type='treasury_opening'
                                        AND leg='opening' AND BINARY source_id=BINARY CAST(p_destination AS CHAR) FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incident refund source invalid';
                                END IF;
                                SELECT COALESCE(SUM(amount*100),0) INTO prior_value FROM payment_refunds WHERE payment_id=batch_receipt FOR UPDATE;
                                SELECT COALESCE(SUM(amount*100),0) INTO balance_value FROM transactions WHERE subscriber_id=subscriber_value AND deleted_at IS NULL FOR UPDATE;
                                IF batch_minor>amount_value*100-prior_value OR batch_minor>balance_value
                                    OR EXISTS (SELECT 1 FROM invoices WHERE subscriber_id=subscriber_value AND deleted_at IS NULL
                                        AND status NOT IN ('draft','cancelled') AND amount_paid<total_amount FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incident refund capacity invalid';
                                END IF;
                                INSERT INTO payment_refunds (payment_id,subscriber_id,recorded_by,amount,disbursement_reference,
                                    method,disbursed_on,reason,evidence,created_at,updated_at)
                                VALUES (batch_receipt,subscriber_value,batch_requester,batch_minor/100.00,batch_reference,
                                    'treasury_cash',p_day,batch_reason,batch_evidence,p_recorded,p_recorded);
                                SET refund_channel='cash';
                            SET doc_value=LAST_INSERT_ID();
                            CALL financial_apply_source_ledger('payment_refund',doc_value,
                                CONCAT('استرداد رصيد دائن - ',batch_reference),p_recorded,p_period);
                            CALL financial_refresh_subscriber_balance(subscriber_value,p_period);
                            CALL financial_derive_receipt_allocation(subscriber_value,transfer_allocation);
                            SELECT allocation_hash INTO transfer_hash FROM payment_allocation_revisions
                                WHERE subscriber_id=subscriber_value ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                            IF transfer_hash IS NULL OR BINARY transfer_hash<>BINARY SHA2(transfer_allocation,256) THEN
                                CALL financial_persist_allocation_snapshot(subscriber_value,p_period,transfer_allocation,p_recorded,TRUE);
                                SELECT id INTO transfer_revision_from FROM payment_allocation_revisions
                                    WHERE subscriber_id=subscriber_value ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                            END IF;
                            SET transfer_invoice=0;
                            incident_invoice_loop: LOOP
                                SELECT MIN(id) INTO transfer_next_invoice FROM invoices WHERE subscriber_id=subscriber_value
                                    AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') AND id>transfer_invoice;
                                IF transfer_next_invoice IS NULL THEN LEAVE incident_invoice_loop; END IF;
                                SET transfer_invoice=transfer_next_invoice;
                                CALL financial_apply_invoice_projection(p_period,transfer_invoice,'allocation',NULL,NULL,p_day,p_recorded);
                                CALL financial_apply_invoice_projection(p_period,transfer_invoice,'status',NULL,NULL,p_day,p_recorded);
                            END LOOP;
                            IF EXISTS (SELECT 1 FROM invoices WHERE subscriber_id=subscriber_value AND deleted_at IS NULL
                                AND status NOT IN ('draft','cancelled') AND amount_paid<total_amount FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incident refund affects settled invoices';
                            END IF;
                            INSERT INTO treasury_postings (treasury_account_id,payment_refund_id,kind,amount_minor,
                                effective_on,evidence_reference,posted_by,created_at,updated_at)
                            VALUES (p_destination,doc_value,'payment_refund',-batch_minor,p_day,batch_reference,batch_requester,p_recorded,p_recorded);
                            SET refund_posting=LAST_INSERT_ID();
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (batch_requester,'treasury.posted','treasury_posting',CAST(refund_posting AS CHAR),
                                JSON_OBJECT('treasury_account_id',p_destination,'cash_handover_id',NULL,'payment_refund_id',doc_value,
                                    'kind','payment_refund','amount_minor',-batch_minor,'effective_on',CAST(p_day AS CHAR),'evidence_reference',batch_reference),
                                'internal',p_recorded,p_recorded,p_recorded);
                            SELECT id INTO transfer_out FROM transactions WHERE HEX(reference_type)='__REFUND_TYPE__'
                                AND reference_id=doc_value AND type='payment_refund' AND deleted_at IS NULL FOR UPDATE;
                            SELECT fence_epoch INTO transfer_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO transfer_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            SET transfer_out_bytes=CONCAT('{"format":1,"transaction_id":"',transfer_out,
                                '","subscriber_id":"',subscriber_value,'","original_meter_id":null,"posting_type":"payment_refund","reference_type":',
                                JSON_QUOTE(CONVERT(UNHEX('__REFUND_TYPE__') USING utf8mb4)),
                                ',"reference_id":"',doc_value,'","amount_minor":"',-batch_minor,'","currency":"YER"}');
                            SET refund_ledger_hash=SHA2(transfer_out_bytes,256);
                            SET transfer_in_bytes=CONCAT('{"format":1,"posting_id":"',refund_posting,
                                '","kind":"payment_refund","account_id":"',p_destination,'","channel":"',refund_channel,'","source_id":"',doc_value,
                                '","parent":{"payment_id":"',batch_receipt,'","subscriber_id":"',subscriber_value,
                                '","refund_ledger_hash":"',refund_ledger_hash,'","reason":',JSON_QUOTE(batch_reason),
                                '},"source_actor":"',batch_requester,'","posted_by":"',batch_requester,'","amount_minor":"',-batch_minor,
                                '","effective_on":"',p_day,'","reference":',JSON_QUOTE(batch_reference),
                                ',"evidence":',JSON_QUOTE(batch_evidence),',"currency":"YER"}');
                            SET transfer_out_leg=CONCAT('{"source_type":"ledger_transaction","source_id":"',transfer_out,
                                '","leg":"subscriber","amount_minor":"',-batch_minor,'","currency":"YER","source_hash":"',refund_ledger_hash,'"}');
                            SET transfer_in_leg=CONCAT('{"source_type":"treasury_posting","source_id":"',refund_posting,
                                '","leg":"treasury","amount_minor":"',-batch_minor,'","currency":"YER","source_hash":"',SHA2(transfer_in_bytes,256),'"}');
                            SET transfer_registry=CONCAT('{"format":1,"operation_uuid":"',batch_uuid,'","scope":"water","period_id":',p_period,
                                ',"effective_on":"',p_day,'","epoch":',transfer_epoch,',"version":',transfer_version,',"legs":[',
                                transfer_out_leg,',',transfer_in_leg,']}');
                            CALL financial_record_operation(batch_uuid,'water',p_period,p_day,transfer_epoch,transfer_version,
                                DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(transfer_registry,256),transfer_registry);

                                INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                VALUES (p_actor,'financial.completed_cash_refund',CONVERT(UNHEX('__REFUND_TYPE__') USING utf8mb4),CAST(doc_value AS CHAR),
                                    JSON_OBJECT('refund_id',doc_value,'payment_id',batch_receipt,'recorded_by',batch_requester,'account_id',p_destination,
                                    'posting_id',refund_posting,'operation_uuid',batch_uuid,'amount_minor',batch_minor,'reference',batch_reference,
                                    'effective_on',CAST(p_day AS CHAR),'confirmation',p_evidence),'internal',p_recorded,p_recorded,p_recorded);
                                IF NOT EXISTS (SELECT 1 FROM financial_posting_operations o
                                    JOIN financial_posting_events e ON BINARY e.operation_uuid=BINARY o.operation_uuid AND e.source_type='treasury_posting' AND e.leg='treasury'
                                    JOIN treasury_postings x ON BINARY e.source_id=BINARY CAST(x.id AS CHAR) AND x.treasury_account_id=p_destination
                                        AND x.kind='payment_refund' AND x.amount_minor=-batch_minor AND e.amount_minor=x.amount_minor
                                    JOIN payment_refunds f ON f.id=x.payment_refund_id AND f.amount*100=batch_minor
                                    JOIN audit_events a ON a.event='financial.completed_cash_refund' AND HEX(a.entity_type)='__REFUND_TYPE__'
                                        AND BINARY a.entity_id=BINARY CAST(f.id AS CHAR) AND a.actor_user_id=p_actor
                                        AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.operation_uuid'))=BINARY batch_uuid
                                        AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.confirmation'))=BINARY p_evidence
                                    WHERE BINARY o.operation_uuid=BINARY batch_uuid AND o.scope_key='water' AND o.period_id=p_period AND o.effective_on=p_day FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch posting missing';
                                END IF;
                                SET batch_posted=batch_posted+batch_minor;
                            ELSEIF EXISTS (SELECT 1 FROM financial_posting_operations o WHERE BINARY o.operation_uuid=BINARY batch_uuid FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected refund batch posting';
                            END IF;
                            SET batch_total=batch_total+batch_minor;
                            SET batch_index=batch_index+1;
                        END WHILE;
                        IF NOT COALESCE(batch_total=JSON_EXTRACT(batch_binding,'$.total_claimed_minor')
                            AND batch_posted=JSON_EXTRACT(batch_binding,'$.posting_required_minor')
                            AND batch_recorded-batch_posted=batch_observed,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch arithmetic invalid';
                        END IF;
                        IF NOT COALESCE((SELECT opening_minor FROM treasury_accounts WHERE id=p_destination FOR UPDATE)
                            +(SELECT COALESCE(SUM(amount_minor),0) FROM treasury_postings WHERE treasury_account_id=p_destination FOR UPDATE)=batch_observed,0)
                            OR EXISTS (SELECT a.treasury_account_id FROM held_cash_shadow_reinstatements r
                                JOIN held_cash_active_releases a ON a.journal_id=r.journal_id
                                WHERE r.revision_id>batch_start_revision GROUP BY a.treasury_account_id
                                HAVING NOT COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(batch_state,
                                    CONCAT('$.margins.a',a.treasury_account_id))) AS SIGNED)>=SUM(CAST(r.before_minor AS DECIMAL(65,0))-CAST(r.after_minor AS DECIMAL(65,0)))
                                    +IF(a.treasury_account_id=p_destination,batch_posted,0),0)) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund batch final liquidity invalid';
                        END IF;
                        SET intent_value=JSON_OBJECT('format',IF(batch_count=1 OR batch_total=batch_posted,'signed-v2','mixed-v1'),
                            'account_id',p_destination,'count_id',p_payment,'incident_count',batch_count,
                            'total_claimed_minor',CAST(batch_total AS SIGNED),'posting_required_minor',CAST(batch_posted AS SIGNED),
                            'recorded_balance_minor',batch_recorded,'observed_balance_minor',batch_observed,
                            'proposal_ids_json',predecessor_bytes,'source_binding_json',statement_bytes,
                            'source_binding_sha256',SHA2(statement_bytes,256),'approved_on',CAST(p_day AS CHAR),
                            'confirmation',p_evidence,'financial_posting_created',JSON_EXTRACT(IF(batch_posted>0,'true','false'),'$'));
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.completed_cash_refund_batch_approved','completed_cash_refund_request',CAST(p_payment AS CHAR),
                            intent_value,'internal',p_recorded,p_recorded,p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS batch_approval_id;
                        LEAVE main;
                    END IF;
                    IF BINARY p_kind IN (BINARY 'record_doc',BINARY 'review_doc',BINARY 'attest_source') THEN
                        SET predecessor_bytes=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.proposal'));
                        SET document_bytes=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.document'));
                        SET digest_value=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.digest'));
                        IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                            OR NOT COALESCE(JSON_LENGTH(p_reason)=IF(BINARY p_kind=BINARY 'attest_source',9,3) AND JSON_VALID(predecessor_bytes)
                                AND REGEXP_LIKE(digest_value,'^[0-9a-f]{64}$','c')
                                AND REGEXP_LIKE(p_method,'^[A-Z0-9][A-Z0-9._/-]{2,149}$','c')
                                AND p_minor BETWEEN 20 AND 5242880
                                AND p_day=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR))
                                AND ((BINARY p_kind=BINARY 'record_doc' AND p_destination IS NULL
                                    AND BINARY p_evidence=BINARY 'Record refund document')
                                    OR (BINARY p_kind IN (BINARY 'review_doc',BINARY 'attest_source') AND p_destination>0
                                        AND JSON_VALID(document_bytes) AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 20 AND 2000)),0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations o WHERE BINARY o.operation_uuid=BINARY p_reference FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events x WHERE x.event='financial.completed_cash_refund_resolution_approved'
                                AND BINARY x.entity_id=BINARY p_reference FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document authority invalid';
                        END IF;
                        SELECT JSON_OBJECT('request_id',q.id,'decision_id',d.id,'proposal_id',z.id,
                            'proposal_hash',SHA2(predecessor_bytes,256),'operation_uuid',q.entity_id,
                            'payment_id',p.id,'account_id',c.treasury_account_id,
                            'claimed_amount',JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.amount')),
                            'refund_reference',JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reference')),
                            'classification',JSON_UNQUOTE(JSON_EXTRACT(z.`after`,'$.classification')),
                            'document_reference',p_method,'sha256',digest_value,'byte_count',p_minor,'recorded_on',CAST(p_day AS CHAR))
                            INTO intent_value FROM audit_events z
                            JOIN audit_events q ON q.id=JSON_EXTRACT(z.`after`,'$.request_id')
                                AND q.event='financial.completed_cash_refund_requested' AND q.entity_type='completed_cash_refund_request'
                                AND q.source='internal' AND BINARY q.entity_id=BINARY p_reference
                            JOIN audit_events d ON d.id=JSON_EXTRACT(z.`after`,'$.decision_id')
                                AND d.event='financial.completed_cash_refund_closed' AND d.entity_type='completed_cash_refund_request'
                                AND d.source='internal' AND BINARY d.entity_id=BINARY q.entity_id
                                AND JSON_EXTRACT(d.`after`,'$.request_id')=q.id
                            JOIN payments p ON p.id=JSON_EXTRACT(q.`after`,'$.payment_id') AND p.deleted_at IS NULL
                            JOIN treasury_cash_counts c ON c.id=JSON_EXTRACT(z.`after`,'$.count_id')
                                AND c.treasury_account_id=JSON_EXTRACT(q.`after`,'$.account_id')
                            JOIN treasury_cash_count_reviews v ON v.id=JSON_EXTRACT(z.`after`,'$.review_id')
                                AND v.treasury_cash_count_id=c.id AND v.accepted=1
                            WHERE z.id=p_payment AND z.event IN ('financial.completed_cash_refund_resolution_proposed','financial.completed_cash_refund_resolution_revised')
                                AND z.entity_type='completed_cash_refund_request' AND z.source='internal'
                                AND z.`after`=CAST(predecessor_bytes AS JSON)
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(z.`after`,'$.operation_uuid'))=BINARY p_reference
                                AND p_actor NOT IN(q.actor_user_id,d.actor_user_id,p.user_id,c.counted_by,v.reviewed_by)
                                AND NOT EXISTS (SELECT 1 FROM cash_sessions j WHERE j.id=p.cash_session_id AND j.user_id=p_actor)
                                AND NOT EXISTS (SELECT 1 FROM audit_events h WHERE h.event IN ('financial.completed_cash_refund_resolution_proposed','financial.completed_cash_refund_resolution_revised')
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(h.`after`,'$.operation_uuid'))=BINARY p_reference
                                    AND (h.id>z.id OR h.actor_user_id=p_actor)) FOR UPDATE;
                        IF intent_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document proposal invalid';
                        END IF;
                        IF BINARY p_kind=BINARY 'record_doc' THEN
                            IF EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.completed_cash_refund_document_recorded'
                                AND (BINARY a.entity_id=BINARY digest_value OR JSON_EXTRACT(a.`after`,'$.proposal_id')=p_payment
                                    OR BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.document_reference'))=BINARY p_method) FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document already reserved';
                            END IF;
                        ELSE
                            SELECT a.`after`,a.actor_user_id INTO document_value,document_actor FROM audit_events a
                                WHERE a.id=p_destination AND a.event='financial.completed_cash_refund_document_recorded'
                                AND a.entity_type='completed_cash_refund_request' AND a.source='internal'
                                AND a.id>p_payment AND BINARY a.entity_id=BINARY digest_value
                                AND a.actor_user_id<>p_actor FOR UPDATE;
                            IF document_value IS NULL OR NOT COALESCE(document_value=CAST(document_bytes AS JSON)
                                AND JSON_REMOVE(document_value,'$.recorded_on')=JSON_REMOVE(intent_value,'$.recorded_on')
                                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(document_value,'$.recorded_on')) AS DATE)<=p_day,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document source invalid';
                            END IF;
                            IF BINARY p_kind=BINARY 'review_doc' THEN
                                IF EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.completed_cash_refund_document_reviewed'
                                    AND BINARY a.entity_id=BINARY digest_value FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document review invalid';
                                END IF;
                                SET intent_value=JSON_OBJECT('document_id',p_destination,'document_hash',SHA2(document_bytes,256),
                                    'sha256',digest_value,'operation_uuid',p_reference,'proposal_id',p_payment,
                                    'reviewed_on',CAST(p_day AS CHAR),'confirmation',p_evidence,
                                    'bytes_matched',JSON_EXTRACT('true','$'),'external_authenticity_verified',JSON_EXTRACT('false','$'),
                                    'closure_authorized',JSON_EXTRACT('false','$'));
                            ELSE
                                SET review_bytes=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.review'));
                                SET statement_bytes=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.statement'));
                                SET source_issuer=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.issuer'));
                                SET source_reference=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.source_reference'));
                                SET source_signature=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.signature'));
                                SET source_key=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.key_fingerprint'));
                                IF NOT COALESCE(JSON_VALID(review_bytes) AND JSON_VALID(statement_bytes)
                                    AND REGEXP_LIKE(source_issuer,'^[a-z0-9][a-z0-9_-]{2,63}$','c')
                                    AND REGEXP_LIKE(source_reference,'^[A-Z0-9][A-Z0-9._/-]{2,149}$','c')
                                    AND REGEXP_LIKE(source_key,'^[0-9a-f]{64}$','c')
                                    AND OCTET_LENGTH(FROM_BASE64(source_signature))=64
                                    AND BINARY REPLACE(TO_BASE64(FROM_BASE64(source_signature)),CHAR(10),'')=BINARY source_signature
                                    AND CAST(statement_bytes AS JSON)=JSON_OBJECT(
                                        'purpose','water.completed-cash-refund.source-attestation.v1',
                                        'issuer',source_issuer,'source_reference',source_reference,'document',document_value),0) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund source statement invalid';
                                END IF;
                                SELECT a.id,a.`after` INTO review_id,review_value FROM audit_events a
                                    WHERE a.event='financial.completed_cash_refund_document_reviewed'
                                    AND a.entity_type='completed_cash_refund_request' AND a.source='internal'
                                    AND BINARY a.entity_id=BINARY digest_value AND a.id>p_destination
                                    AND a.actor_user_id NOT IN(p_actor,document_actor)
                                    AND a.`after`=CAST(review_bytes AS JSON)
                                    AND JSON_EXTRACT(a.`after`,'$.document_id')=p_destination
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.document_hash'))=BINARY SHA2(document_bytes,256)
                                    AND JSON_EXTRACT(a.`after`,'$.proposal_id')=p_payment
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.operation_uuid'))=BINARY p_reference
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.sha256'))=BINARY digest_value
                                    AND JSON_EXTRACT(a.`after`,'$.bytes_matched')=JSON_EXTRACT('true','$')
                                    AND JSON_EXTRACT(a.`after`,'$.closure_authorized')=JSON_EXTRACT('false','$')
                                    AND JSON_EXTRACT(a.`after`,'$.external_authenticity_verified')=JSON_EXTRACT('false','$')
                                    AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.reviewed_on')) AS DATE)>=CAST(JSON_UNQUOTE(JSON_EXTRACT(document_value,'$.recorded_on')) AS DATE)
                                    AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.reviewed_on')) AS DATE)<=p_day FOR UPDATE;
                                IF review_value IS NULL OR EXISTS (SELECT 1 FROM audit_events a
                                    WHERE a.event='financial.completed_cash_refund_source_attested' AND (
                                        JSON_EXTRACT(a.`after`,'$.document_id')=p_destination
                                        OR (BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.issuer'))=BINARY source_issuer
                                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.source_reference'))=BINARY source_reference)) FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund source review invalid or duplicate';
                                END IF;
                                -- Signature trust is verified against deployment keys in PHP, and
                                -- revalidated at use. This procedure binds its evidence, not trust.
                                SET intent_value=JSON_OBJECT('document_id',p_destination,'document_hash',SHA2(document_bytes,256),
                                    'byte_review_id',review_id,'byte_review_hash',SHA2(review_bytes,256),
                                    'operation_uuid',p_reference,'proposal_id',p_payment,'issuer',source_issuer,
                                    'source_reference',source_reference,'public_key_sha256',source_key,
                                    'statement_sha256',SHA2(statement_bytes,256),'signature',source_signature,
                                    'substantive_review',p_evidence,'attested_on',CAST(p_day AS CHAR),
                                    'trusted_signature_verified',JSON_EXTRACT('true','$'),
                                    'physical_fact_automatically_verified',JSON_EXTRACT('false','$'),
                                    'closure_authorized',JSON_EXTRACT('false','$'));
                            END IF;
                        END IF;
                        IF BINARY p_kind<>BINARY 'attest_source' THEN
                            IF NOT COALESCE(JSON_CONTAINS(JSON_EXTRACT(document_authority,'$.document'),intent_value)
                                AND JSON_CONTAINS(intent_value,JSON_EXTRACT(document_authority,'$.document')),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document permit mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(document_ticket,CONCAT('refund_doc_',p_kind),p_actor,p_period,SHA2(document_payload,256));
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,CASE BINARY p_kind WHEN BINARY 'record_doc' THEN 'financial.completed_cash_refund_document_recorded' WHEN BINARY 'review_doc' THEN 'financial.completed_cash_refund_document_reviewed' ELSE 'financial.completed_cash_refund_source_attested' END,
                            'completed_cash_refund_request',digest_value,intent_value,'internal',p_recorded,p_recorded,p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS id;
                        LEAVE main;
                    END IF;
                    IF BINARY p_kind IN (BINARY 'propose',BINARY 'revise',BINARY 'revise_group') THEN
                        SET revision_group=(BINARY p_kind=BINARY 'revise_group');
                        IF revision_group THEN
                            SET revision_account=p_payment;
                            SET revision_members=JSON_EXTRACT(document_authority,'$.document.members');
                            SET revision_size=JSON_LENGTH(revision_members);
                            IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                                OR NOT COALESCE(JSON_TYPE(revision_members)='ARRAY' AND revision_size BETWEEN 2 AND 50
                                    AND JSON_EXTRACT(document_authority,'$.document.count_id')=p_destination
                                    AND BINARY p_reason=BINARY 'Completed refund group revision',0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund group revision authority invalid';
                            END IF;
                            CALL financial_consume_operation_permit(document_ticket,'refund_doc_revise_group',p_actor,p_period,SHA2(document_payload,256));
                        ELSE
                            SET revision_size=1;
                        END IF;
                        revision_loop: WHILE revision_index<revision_size DO
                        SET intent_value=NULL;
                        SET predecessor_value=NULL;
                        IF revision_group THEN
                            SET revision_member=JSON_EXTRACT(revision_members,CONCAT('$[',revision_index,']'));
                            SET p_kind='revise';
                            SET p_payment=JSON_EXTRACT(revision_member,'$.proof.request_id');
                            SET p_minor=JSON_EXTRACT(revision_member,'$.proof.supersedes_id');
                            SET p_reference=JSON_UNQUOTE(JSON_EXTRACT(revision_member,'$.proof.operation_uuid'));
                            SET p_method=JSON_UNQUOTE(JSON_EXTRACT(revision_member,'$.proof.classification'));
                            SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(revision_member,'$.proof.evidence'));
                            SET p_reason=JSON_UNQUOTE(JSON_EXTRACT(revision_member,'$.binding'));
                            IF NOT COALESCE(JSON_EXTRACT(revision_member,'$.proof.account_id')=revision_account
                                AND JSON_EXTRACT(revision_member,'$.proof.count_id')=p_destination,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund group member authority invalid';
                            END IF;
                        END IF;
                        IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                            OR NOT COALESCE(p_destination>0 AND ((BINARY p_kind=BINARY 'propose' AND p_minor IS NULL AND BINARY p_reason=BINARY 'Completed refund proposal')
                                OR (BINARY p_kind=BINARY 'revise' AND p_minor>0 AND JSON_VALID(p_reason)))
                                AND BINARY p_method IN (BINARY 'no_disbursement',BINARY 'cash_returned',BINARY 'posting_required')
                                AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 20 AND 2000
                                AND p_day=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR)),0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations o WHERE BINARY o.operation_uuid=BINARY p_reference FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE BINARY a.entity_id=BINARY p_reference
                                AND (a.event='financial.completed_cash_refund_resolution_approved'
                                    OR (BINARY p_kind=BINARY 'propose' AND a.event='financial.completed_cash_refund_resolution_proposed')) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund proposal authority invalid';
                        END IF;
                        SELECT JSON_OBJECT('request_id',q.id,'decision_id',d.id,'operation_uuid',q.entity_id,
                            'account_id',a.id,'payment_id',p.id,'claimed_amount',JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.amount')),
                            'reference',JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reference')),
                            'count_id',c.id,'review_id',v.id,'count_audit_id',o.id,'review_audit_id',r.id,
                            'counted_minor',CAST(c.counted_minor AS SIGNED),'recorded_minor',CAST(c.recorded_minor AS SIGNED),
                            'variance_minor',CAST(c.variance_minor AS SIGNED),'ledger_hash',c.ledger_hash,
                            'classification',p_method,'evidence',p_evidence,'proposed_on',CAST(p_day AS CHAR),
                            'incident_unresolved',JSON_EXTRACT('true','$'))
                            INTO intent_value FROM audit_events q
                            JOIN payments p ON p.id=JSON_EXTRACT(q.`after`,'$.payment_id') AND p.deleted_at IS NULL
                            JOIN treasury_accounts a ON a.id=JSON_EXTRACT(q.`after`,'$.account_id') AND a.channel='cash'
                            JOIN audit_events d ON d.event='financial.completed_cash_refund_closed'
                                AND d.entity_type='completed_cash_refund_request' AND d.source='internal'
                                AND BINARY d.entity_id=BINARY q.entity_id AND JSON_EXTRACT(d.`after`,'$.request_id')=q.id
                            JOIN treasury_cash_counts c ON c.id=p_destination AND c.treasury_account_id=a.id
                            JOIN treasury_cash_count_reviews v ON v.treasury_cash_count_id=c.id AND v.accepted=1
                            JOIN audit_events o ON o.event='treasury.cash_count_recorded' AND o.entity_type='treasury_cash_count'
                                AND BINARY o.entity_id=BINARY CAST(c.id AS CHAR) AND o.actor_user_id=c.counted_by
                            JOIN audit_events r ON r.event='treasury.cash_count_reviewed' AND r.entity_type='treasury_cash_count_review'
                                AND BINARY r.entity_id=BINARY CAST(v.id AS CHAR) AND r.actor_user_id=v.reviewed_by
                            WHERE q.id=p_payment AND q.event='financial.completed_cash_refund_requested'
                                AND q.entity_type='completed_cash_refund_request' AND q.source='internal'
                                AND BINARY q.entity_id=BINARY p_reference
                                AND JSON_EXTRACT(q.`after`,'$.requested_by')=q.actor_user_id
                                AND p_actor NOT IN(q.actor_user_id,p.user_id)
                                AND c.counted_by NOT IN(q.actor_user_id,p.user_id)
                                AND v.reviewed_by NOT IN(q.actor_user_id,p.user_id,c.counted_by)
                                AND NOT EXISTS (SELECT 1 FROM cash_sessions z WHERE z.id=p.cash_session_id
                                    AND z.user_id IN(p_actor,c.counted_by,v.reviewed_by))
                                AND o.id>d.id AND r.id>o.id
                                AND CAST(c.variance_minor AS DECIMAL(65,0))=CAST(c.counted_minor AS DECIMAL(65,0))-CAST(c.recorded_minor AS DECIMAL(65,0))
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(o.`after`,'$.ledger_hash'))=BINARY c.ledger_hash
                                AND JSON_EXTRACT(o.`after`,'$.counted_minor')=c.counted_minor
                                AND JSON_EXTRACT(o.`after`,'$.recorded_minor')=c.recorded_minor
                                AND JSON_EXTRACT(o.`after`,'$.variance_minor')=c.variance_minor
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(o.`after`,'$.reference'))=BINARY c.reference
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(o.`after`,'$.evidence'))=BINARY c.evidence
                                AND JSON_EXTRACT(r.`after`,'$.treasury_cash_count_id')=c.id
                                AND JSON_EXTRACT(r.`after`,'$.accepted')=JSON_EXTRACT('true','$')
                                AND JSON_EXTRACT(r.`after`,'$.financial_adjustment_created')=JSON_EXTRACT('false','$')
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(r.`after`,'$.evidence'))=BINARY v.evidence
                                FOR UPDATE;
                        IF intent_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund proposal source invalid';
                        END IF;
                        IF BINARY p_kind=BINARY 'revise' THEN
                            SET predecessor_bytes=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.predecessor'));
                            SET group_hash=IF(JSON_TYPE(JSON_EXTRACT(p_reason,'$.group_hash'))='NULL',NULL,
                                JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.group_hash')));
                            IF NOT COALESCE(JSON_LENGTH(p_reason)=2 AND JSON_VALID(predecessor_bytes)
                                AND ((NOT revision_group AND group_hash IS NULL) OR (revision_group AND REGEXP_LIKE(group_hash,'^[0-9a-f]{64}$','c'))),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund revision input invalid';
                            END IF;
                            SELECT a.`after` INTO predecessor_value FROM audit_events a
                                WHERE a.id=p_minor AND a.event IN ('financial.completed_cash_refund_resolution_proposed','financial.completed_cash_refund_resolution_revised')
                                AND a.entity_type='completed_cash_refund_request' AND a.source='internal'
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.operation_uuid'))=BINARY p_reference
                                AND JSON_EXTRACT(a.`after`,'$.request_id')=p_payment
                                AND JSON_EXTRACT(a.`after`,'$.decision_id')=JSON_EXTRACT(intent_value,'$.decision_id')
                                AND JSON_EXTRACT(a.`after`,'$.count_id')<p_destination
                                AND a.id<JSON_EXTRACT(intent_value,'$.count_audit_id')
                                AND NOT EXISTS (SELECT 1 FROM audit_events b
                                    WHERE b.event='financial.completed_cash_refund_resolution_revised'
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(b.`after`,'$.operation_uuid'))=BINARY p_reference
                                    AND b.id>a.id) FOR UPDATE;
                            IF predecessor_value IS NULL OR NOT COALESCE(predecessor_value=CAST(predecessor_bytes AS JSON),0)
                                OR NOT EXISTS (SELECT 1 FROM treasury_cash_counts c WHERE c.id=p_destination
                                    AND DATE(c.observed_at)=p_day
                                    AND NOT EXISTS (SELECT 1 FROM treasury_cash_counts n WHERE n.treasury_account_id=c.treasury_account_id AND n.id>c.id)
                                    AND NOT EXISTS (SELECT 1 FROM treasury_cash_adjustments x WHERE x.treasury_cash_count_id=c.id) FOR UPDATE)
                                OR (group_hash IS NULL AND JSON_EXTRACT(intent_value,'$.variance_minor')<>
                                    IF(BINARY p_method=BINARY 'posting_required',
                                        -CAST(JSON_UNQUOTE(JSON_EXTRACT(intent_value,'$.claimed_amount')) AS DECIMAL(14,2))*100,0))
                                OR (group_hash IS NOT NULL AND BINARY JSON_UNQUOTE(JSON_EXTRACT(predecessor_value,'$.classification'))<>BINARY p_method) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund revision source invalid';
                            END IF;
                            SET intent_value=JSON_SET(intent_value,'$.supersedes_id',p_minor,
                                '$.supersedes_hash',SHA2(predecessor_bytes,256));
                            IF group_hash IS NOT NULL THEN
                                SET intent_value=JSON_SET(intent_value,'$.group_revision_hash',group_hash);
                            END IF;
                        END IF;
                        IF revision_group THEN
                            IF NOT COALESCE(JSON_CONTAINS(JSON_EXTRACT(revision_member,'$.proof'),intent_value)
                                AND JSON_CONTAINS(intent_value,JSON_EXTRACT(revision_member,'$.proof')),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund group revision permit mismatch';
                            END IF;
                        ELSE
                            IF NOT COALESCE(JSON_CONTAINS(JSON_EXTRACT(document_authority,'$.document'),intent_value)
                                AND JSON_CONTAINS(intent_value,JSON_EXTRACT(document_authority,'$.document')),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document permit mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(document_ticket,CONCAT('refund_doc_',p_kind),p_actor,p_period,SHA2(document_payload,256));
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,IF(BINARY p_kind=BINARY 'revise','financial.completed_cash_refund_resolution_revised','financial.completed_cash_refund_resolution_proposed'),
                            'completed_cash_refund_request',IF(BINARY p_kind=BINARY 'revise',CONCAT(p_reference,':',p_destination),p_reference),
                            intent_value,'internal',p_recorded,p_recorded,p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        SET revision_index=revision_index+1;
                        END WHILE revision_loop;
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS id;
                        LEAVE main;
                    END IF;
                    IF BINARY p_kind=BINARY 'close_request' THEN
                        IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                            OR p_destination IS NOT NULL OR p_minor IS NOT NULL
                            OR NOT COALESCE(BINARY p_method IN (BINARY 'rejected',BINARY 'withdrawn')
                                AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 20 AND 2000
                                AND BINARY p_reason=BINARY 'Completed refund decision'
                                AND p_day=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR))
                                AND REGEXP_LIKE(p_reference,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c'),0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations o WHERE BINARY o.operation_uuid=BINARY p_reference FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.completed_cash_refund_closed'
                                AND BINARY a.entity_id=BINARY p_reference FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund decision authority invalid';
                        END IF;
                        SELECT JSON_OBJECT('request_id',q.id,'operation_uuid',q.entity_id,'decision',p_method,
                            'reason',p_evidence,'decided_on',CAST(p_day AS CHAR),'incident_unresolved',JSON_EXTRACT('true','$'))
                            INTO intent_value FROM audit_events q
                            JOIN payments p ON p.id=JSON_EXTRACT(q.`after`,'$.payment_id') AND p.deleted_at IS NULL
                            WHERE q.id=p_payment AND q.event='financial.completed_cash_refund_requested'
                                AND q.entity_type='completed_cash_refund_request' AND q.source='internal'
                                AND BINARY q.entity_id=BINARY p_reference
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.operation_uuid'))=BINARY p_reference
                                AND JSON_EXTRACT(q.`after`,'$.requested_by')=q.actor_user_id
                                AND ((BINARY p_method=BINARY 'withdrawn' AND q.actor_user_id=p_actor)
                                    OR (BINARY p_method=BINARY 'rejected' AND q.actor_user_id<>p_actor AND p.user_id<>p_actor
                                        AND NOT EXISTS (SELECT 1 FROM cash_sessions c WHERE c.id=p.cash_session_id AND c.user_id=p_actor)))
                                FOR UPDATE;
                        IF intent_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund decision source invalid';
                        END IF;
                        IF NOT COALESCE(JSON_CONTAINS(JSON_EXTRACT(document_authority,'$.document'),intent_value)
                            AND JSON_CONTAINS(intent_value,JSON_EXTRACT(document_authority,'$.document')),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document permit mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(document_ticket,CONCAT('refund_doc_',p_kind),p_actor,p_period,SHA2(document_payload,256));
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.completed_cash_refund_closed','completed_cash_refund_request',p_reference,
                            intent_value,'internal',p_recorded,p_recorded,p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS id;
                        LEAVE main;
                    END IF;
                    IF BINARY p_kind=BINARY 'prove_refund' THEN
                        IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                            OR p_minor IS NOT NULL OR p_method IS NOT NULL OR p_destination IS NULL
                            OR CHAR_LENGTH(TRIM(p_evidence)) NOT BETWEEN 20 AND 2000
                            OR BINARY p_reason<>BINARY 'Completed refund proof'
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web') THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund proof authority invalid';
                        END IF;
                        SELECT JSON_OBJECT('refund_id',r.id,'payment_id',r.payment_id,'recorded_by',r.recorded_by,
                            'account_id',t.treasury_account_id,'posting_id',t.id,'operation_uuid',o.operation_uuid,
                            'amount_minor',CAST(r.amount*100 AS SIGNED),'reference',r.disbursement_reference,
                            'effective_on',CAST(r.disbursed_on AS CHAR),'confirmation',p_evidence)
                            INTO intent_value FROM payment_refunds r
                            JOIN payments p ON p.id=r.payment_id AND p.subscriber_id=r.subscriber_id
                            JOIN treasury_postings t ON t.payment_refund_id=r.id AND t.kind='payment_refund'
                                AND t.amount_minor=-r.amount*100 AND t.effective_on=r.disbursed_on
                                AND t.posted_by=r.recorded_by AND t.evidence_reference=r.disbursement_reference
                            JOIN treasury_accounts a ON a.id=t.treasury_account_id AND a.channel='cash'
                            JOIN transactions l ON l.reference_id=r.id AND HEX(l.reference_type)='__REFUND_TYPE__'
                                AND l.type='payment_refund' AND l.subscriber_id=r.subscriber_id
                                AND l.amount=-r.amount AND l.deleted_at IS NULL
                            JOIN financial_posting_operations o ON BINARY o.operation_uuid=BINARY p_reference AND o.scope_key='water'
                                AND o.period_id=p_period AND o.effective_on=p_day
                            JOIN financial_posting_events e ON BINARY e.operation_uuid=BINARY o.operation_uuid AND e.scope_key='water'
                                AND e.source_type='ledger_transaction' AND e.leg='subscriber'
                                AND BINARY e.source_id=BINARY CAST(l.id AS CHAR) AND e.amount_minor=-r.amount*100 AND e.currency='YER'
                            JOIN financial_posting_events f ON BINARY f.operation_uuid=BINARY o.operation_uuid AND f.scope_key='water'
                                AND f.source_type='treasury_posting' AND f.leg='treasury'
                                AND BINARY f.source_id=BINARY CAST(t.id AS CHAR) AND f.amount_minor=-r.amount*100 AND f.currency='YER'
                            JOIN audit_events q ON q.event='financial.completed_cash_refund_requested'
                                AND q.entity_type='completed_cash_refund_request' AND BINARY q.entity_id=BINARY o.operation_uuid
                                AND q.source='internal' AND q.actor_user_id=r.recorded_by
                                AND JSON_EXTRACT(q.`after`,'$.payment_id')=r.payment_id
                                AND JSON_EXTRACT(q.`after`,'$.account_id')=a.id
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.amount'))=BINARY CAST(r.amount AS CHAR)
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reference'))=BINARY r.disbursement_reference
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.date'))=BINARY CAST(r.disbursed_on AS CHAR)
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reason'))=BINARY r.reason
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.evidence'))=BINARY r.evidence
                            WHERE r.id=p_payment AND r.method='treasury_cash' AND t.treasury_account_id=p_destination
                                AND r.recorded_by<>p_actor AND p.user_id<>p_actor AND r.disbursed_on=p_day
                                AND NOT EXISTS (SELECT 1 FROM cash_sessions s WHERE s.id=p.cash_session_id AND s.user_id=p_actor)
                                AND NOT EXISTS (SELECT 1 FROM financial_posting_events x WHERE BINARY x.operation_uuid=BINARY o.operation_uuid
                                    AND x.id NOT IN (e.id,f.id)) FOR UPDATE;
                        IF intent_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund proof source invalid';
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.completed_cash_refund',CONVERT(UNHEX('__REFUND_TYPE__') USING utf8mb4),
                            CAST(p_payment AS CHAR),intent_value,'internal',p_recorded,p_recorded,p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS id;
                        LEAVE main;
                    ELSEIF BINARY p_kind=BINARY 'request' THEN
                        IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL
                            OR NOT COALESCE(p_destination>0 AND p_minor BETWEEN 1 AND 999999999999
                                AND REGEXP_LIKE(p_reference,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                                AND CHAR_LENGTH(TRIM(p_method)) BETWEEN 3 AND 150,0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web')
                            OR NOT EXISTS (SELECT 1 FROM payments WHERE id=p_payment AND deleted_at IS NULL AND user_id<>p_actor FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM treasury_accounts WHERE id=p_destination AND channel='cash' AND opening_on<=p_day FOR UPDATE)
                            OR NOT (EXISTS (SELECT 1 FROM held_cash_active_releases WHERE treasury_account_id=p_destination FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM audit_events WHERE event='treasury.held_release_activated'
                                    AND entity_type='held_cash_active_release' AND JSON_EXTRACT(`after`,'$.treasury_account_id')=p_destination FOR UPDATE))
                            OR EXISTS (SELECT 1 FROM audit_events WHERE event='financial.completed_cash_refund_requested'
                                AND (BINARY entity_id=BINARY p_reference OR BINARY JSON_UNQUOTE(JSON_EXTRACT(`after`,'$.reference'))=BINARY p_method) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference=BINARY p_method FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_reference FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completed refund request invalid';
                        END IF;
                        SET intent_value=JSON_OBJECT('payment_id',p_payment,'account_id',p_destination,
                            'amount',CAST(CAST(p_minor/100 AS DECIMAL(12,2)) AS CHAR),
                            'reference',p_method,'date',CAST(p_day AS CHAR),'reason',p_reason,'evidence',p_evidence,
                            'operation_uuid',p_reference,'requested_by',p_actor);
                        IF NOT COALESCE(JSON_CONTAINS(JSON_EXTRACT(document_authority,'$.document'),intent_value)
                            AND JSON_CONTAINS(intent_value,JSON_EXTRACT(document_authority,'$.document')),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund document permit mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(document_ticket,CONCAT('refund_doc_',p_kind),p_actor,p_period,SHA2(document_payload,256));
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.completed_cash_refund_requested','completed_cash_refund_request',p_reference,
                            intent_value,'internal',p_recorded,p_recorded,p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS id;
                        LEAVE main;
                    END IF;
                    SELECT subscriber_id, user_id, cash_session_id, meter_id, retired_meter_id, amount, payment_date, payment_method
                        INTO subscriber_value, collector_value, session_value, meter_value, retired_value, amount_value, date_value, method_value
                        FROM payments WHERE id = p_payment AND deleted_at IS NULL AND voided_at IS NULL AND void_requested_at IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL OR subscriber_value IS NULL
                        OR amount_value <= 0 OR collector_value = p_actor
                        OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id = subscriber_value AND deleted_at IS NULL FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR (session_value IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cash_sessions
                            WHERE id = session_value AND state = 'approved' AND user_id <> p_actor FOR UPDATE))
                        OR EXISTS (SELECT 1 FROM closed_cash_corrections WHERE duplicate_of_id = p_payment FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payment_account_transfers WHERE payment_id = p_payment FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type) = '__PAYMENT_TYPE__'
                            AND reference_id = p_payment AND type = 'payment_reversal' FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM transactions t JOIN financial_posting_events e
                            ON e.source_type = 'ledger_transaction' AND e.leg = 'subscriber' AND e.scope_key = 'water'
                            AND BINARY e.source_id = BINARY CAST(t.id AS CHAR)
                            WHERE HEX(t.reference_type) = '__PAYMENT_TYPE__' AND t.reference_id = p_payment
                            AND t.type = 'payment' AND t.deleted_at IS NULL AND t.subscriber_id = subscriber_value
                            AND t.meter_id <=> meter_value AND t.retired_meter_id <=> retired_value
                            AND t.amount = amount_value AND e.amount_minor = amount_value * 100 FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt correction source invalid';
                    END IF;
                    IF NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                        WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                        AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                        AND (BINARY p_kind = BINARY 'refund' OR
                            (SELECT COUNT(DISTINCT q.name) FROM permissions q WHERE BINARY q.guard_name = BINARY 'web'
                                AND q.name IN ('cash_sessions.approve','payments.void.approve')
                                AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id = q.id
                                    AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')
                                    OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                                        WHERE rp.permission_id = q.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'))) <> 2) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt correction actor invalid';
                    END IF;
                    IF BINARY p_kind = BINARY 'refund' THEN
                        SELECT COALESCE(SUM(amount * 100),0) INTO prior_value FROM payment_refunds WHERE payment_id = p_payment FOR UPDATE;
                        SELECT COALESCE(SUM(amount * 100),0) INTO balance_value FROM transactions WHERE subscriber_id = subscriber_value AND deleted_at IS NULL FOR UPDATE;
                        IF (BINARY p_method=BINARY 'bank_transfer' AND p_destination IS NULL)
                            OR NOT COALESCE(p_minor > 0 AND p_minor <= 999999999999
                            AND p_minor <= amount_value * 100 - prior_value AND p_minor <= balance_value
                            AND p_day >= date_value AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150
                            AND BINARY p_method IN (BINARY 'treasury_cash', BINARY 'bank_transfer'), 0)
                            OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference = BINARY p_reference FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM invoices WHERE subscriber_id = subscriber_value AND deleted_at IS NULL
                                AND status NOT IN ('draft','cancelled') AND amount_paid < total_amount FOR UPDATE)
                            OR (method_value IN ('check','bank_transfer') AND NOT EXISTS (
                                SELECT 1 FROM treasury_bank_collections c JOIN treasury_postings t ON t.treasury_bank_collection_id = c.id
                                JOIN financial_posting_events e ON e.source_type = 'treasury_posting' AND e.scope_key = 'water'
                                    AND BINARY e.source_id = BINARY CAST(t.id AS CHAR)
                                WHERE c.payment_id = p_payment AND t.kind = 'bank_collection' AND t.amount_minor = amount_value * 100 FOR UPDATE)) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt refund capacity or evidence invalid';
                        END IF;
                        IF p_destination IS NOT NULL THEN
                            SELECT channel INTO refund_channel FROM treasury_accounts WHERE id=p_destination
                                AND opening_on<=p_day FOR UPDATE;
                            IF NOT COALESCE(BINARY refund_channel=BINARY IF(BINARY p_method=BINARY 'bank_transfer','bank','cash'),0)
                                OR NOT EXISTS (SELECT 1 FROM financial_posting_events e
                                    JOIN financial_posting_operations o ON BINARY o.operation_uuid=BINARY e.operation_uuid AND o.scope_key='water'
                                    WHERE e.scope_key='water' AND e.source_type='treasury_opening' AND e.leg='opening'
                                    AND BINARY e.source_id=BINARY CAST(p_destination AS CHAR) FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY refund_uuid FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference=BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference=BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM audit_events WHERE event='financial.completed_cash_refund_requested'
                                    AND (BINARY entity_id=BINARY refund_uuid OR
                                        BINARY JSON_UNQUOTE(JSON_EXTRACT(`after`,'$.reference'))=BINARY p_reference) FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM payment_refunds r WHERE r.payment_id=p_payment AND NOT EXISTS (
                                    SELECT 1 FROM transactions t JOIN financial_posting_events e ON e.source_type='ledger_transaction'
                                        AND e.leg='subscriber' AND e.scope_key='water' AND BINARY e.source_id=BINARY CAST(t.id AS CHAR)
                                    JOIN treasury_postings b ON b.payment_refund_id=r.id AND b.kind='payment_refund'
                                    JOIN financial_posting_events f ON f.source_type='treasury_posting' AND f.leg='treasury'
                                        AND f.scope_key='water' AND BINARY f.source_id=BINARY CAST(b.id AS CHAR) AND BINARY f.operation_uuid=BINARY e.operation_uuid
                                    WHERE t.reference_id=r.id AND HEX(t.reference_type)='__REFUND_TYPE__' AND t.type='payment_refund'
                                        AND t.deleted_at IS NULL AND t.subscriber_id=r.subscriber_id AND t.amount=-r.amount
                                        AND b.amount_minor=-r.amount*100 AND e.amount_minor=b.amount_minor AND f.amount_minor=b.amount_minor) FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank refund atomic authority invalid';
                            END IF;
                            SELECT sync_uuid INTO transfer_source_uuid FROM payments WHERE id=p_payment FOR UPDATE;
                            SELECT fence_epoch INTO transfer_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO transfer_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            IF NOT COALESCE(JSON_LENGTH(refund_audit)=IF(BINARY refund_operation=BINARY 'cash_refund',21,18)
                                AND JSON_CONTAINS(refund_audit,JSON_OBJECT(
                                'operation',refund_operation,'scope','water','currency','YER','actor_id',p_actor,
                                'receipt_id',p_payment,'subscriber_id',subscriber_value,'treasury_account_id',p_destination,
                                'amount_minor',p_minor,'source_uuid',transfer_source_uuid,'operation_uuid',refund_uuid,
                                'effective_on',CAST(p_day AS CHAR),'reference',p_reference,'method',p_method,
                                'reason',p_reason,'evidence',p_evidence,'period_id',p_period,'period_version',transfer_version,
                                'fence_epoch',transfer_epoch)),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank refund independent permit mismatch';
                            END IF;
                            IF BINARY refund_operation=BINARY 'cash_refund' THEN
                                SET cash_liquidity=JSON_EXTRACT(refund_audit,'$.liquidity');
                                SET cash_margins=JSON_EXTRACT(refund_audit,'$.affected_margins');
                                SET cash_watermark=__CASH_WATERMARK__;
                                IF NOT COALESCE(JSON_TYPE(cash_liquidity)='OBJECT' AND JSON_TYPE(cash_margins)='OBJECT'
                                    AND JSON_CONTAINS(cash_liquidity,JSON_OBJECT('account_id',p_destination,'channel','cash',
                                        'effective_on',CAST(p_day AS CHAR),'amount_minor',p_minor))
                                    AND BINARY CAST(JSON_EXTRACT(refund_audit,'$.source_watermark') AS CHAR)=BINARY CAST(cash_watermark AS CHAR)
                                    AND (JSON_EXTRACT(cash_liquidity,'$.reserve_enforced')=JSON_EXTRACT('false','$')
                                        OR CAST(JSON_UNQUOTE(JSON_EXTRACT(cash_liquidity,'$.margin_minor')) AS SIGNED)>=p_minor),0)
                                    OR EXISTS (SELECT 1 FROM audit_events WHERE event='financial.completed_cash_refund_requested'
                                        AND BINARY entity_id=BINARY refund_uuid FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash refund liquidity permit stale or invalid';
                                END IF;
                            END IF;
                            CALL financial_consume_operation_permit(source_ticket,refund_operation,p_actor,p_period,SHA2(source_payload,256));
                        END IF;
                        INSERT INTO payment_refunds (payment_id, subscriber_id, recorded_by, amount, disbursement_reference,
                            method, disbursed_on, reason, evidence, created_at, updated_at)
                        VALUES (p_payment, subscriber_value, p_actor, p_minor / 100.00, p_reference, p_method,
                            p_day, p_reason, p_evidence, p_recorded, p_recorded);
                        IF p_destination IS NOT NULL THEN
                            SET doc_value=LAST_INSERT_ID();
                            CALL financial_apply_source_ledger('payment_refund',doc_value,
                                CONCAT('استرداد رصيد دائن - ',p_reference),p_recorded,p_period);
                            CALL financial_refresh_subscriber_balance(subscriber_value,p_period);
                            CALL financial_derive_receipt_allocation(subscriber_value,transfer_allocation);
                            SELECT allocation_hash INTO transfer_hash FROM payment_allocation_revisions
                                WHERE subscriber_id=subscriber_value ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                            IF transfer_hash IS NULL OR BINARY transfer_hash<>BINARY SHA2(transfer_allocation,256) THEN
                                CALL financial_persist_allocation_snapshot(subscriber_value,p_period,transfer_allocation,p_recorded,TRUE);
                                SELECT id INTO transfer_revision_from FROM payment_allocation_revisions
                                    WHERE subscriber_id=subscriber_value ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                            END IF;
                            SET transfer_invoice=0;
                            refund_invoice_loop: LOOP
                                SELECT MIN(id) INTO transfer_next_invoice FROM invoices WHERE subscriber_id=subscriber_value
                                    AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') AND id>transfer_invoice;
                                IF transfer_next_invoice IS NULL THEN LEAVE refund_invoice_loop; END IF;
                                SET transfer_invoice=transfer_next_invoice;
                                CALL financial_apply_invoice_projection(p_period,transfer_invoice,'allocation',NULL,NULL,p_day,p_recorded);
                                CALL financial_apply_invoice_projection(p_period,transfer_invoice,'status',NULL,NULL,p_day,p_recorded);
                            END LOOP;
                            IF EXISTS (SELECT 1 FROM invoices WHERE subscriber_id=subscriber_value AND deleted_at IS NULL
                                AND status NOT IN ('draft','cancelled') AND amount_paid<total_amount FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank refund affects settled invoices';
                            END IF;
                            IF BINARY refund_operation=BINARY 'cash_refund' AND transfer_revision_from IS NOT NULL THEN
                                IF EXISTS (SELECT a.treasury_account_id FROM held_cash_shadow_reinstatements r
                                    JOIN held_cash_active_releases a ON a.journal_id=r.journal_id
                                    WHERE r.revision_id=transfer_revision_from GROUP BY a.treasury_account_id
                                    HAVING NOT COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(cash_margins,
                                        CONCAT('$.a',a.treasury_account_id))) AS SIGNED)>=SUM(CAST(r.before_minor AS DECIMAL(65,0))-CAST(r.after_minor AS DECIMAL(65,0)))
                                        +IF(a.treasury_account_id=p_destination,p_minor,0),0)) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash refund reinstatement liquidity insufficient';
                                END IF;
                            END IF;
                            INSERT INTO treasury_postings (treasury_account_id,payment_refund_id,kind,amount_minor,
                                effective_on,evidence_reference,posted_by,created_at,updated_at)
                            VALUES (p_destination,doc_value,'payment_refund',-p_minor,p_day,p_reference,p_actor,p_recorded,p_recorded);
                            SET refund_posting=LAST_INSERT_ID();
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'treasury.posted','treasury_posting',CAST(refund_posting AS CHAR),
                                JSON_OBJECT('treasury_account_id',p_destination,'cash_handover_id',NULL,'payment_refund_id',doc_value,
                                    'kind','payment_refund','amount_minor',-p_minor,'effective_on',CAST(p_day AS CHAR),'evidence_reference',p_reference),
                                'internal',p_recorded,p_recorded,p_recorded);
                            SELECT id INTO transfer_out FROM transactions WHERE HEX(reference_type)='__REFUND_TYPE__'
                                AND reference_id=doc_value AND type='payment_refund' AND deleted_at IS NULL FOR UPDATE;
                            SELECT fence_epoch INTO transfer_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO transfer_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            SET transfer_out_bytes=CONCAT('{"format":1,"transaction_id":"',transfer_out,
                                '","subscriber_id":"',subscriber_value,'","original_meter_id":null,"posting_type":"payment_refund","reference_type":',
                                JSON_QUOTE(CONVERT(UNHEX('__REFUND_TYPE__') USING utf8mb4)),
                                ',"reference_id":"',doc_value,'","amount_minor":"',-p_minor,'","currency":"YER"}');
                            SET refund_ledger_hash=SHA2(transfer_out_bytes,256);
                            SET transfer_in_bytes=CONCAT('{"format":1,"posting_id":"',refund_posting,
                                '","kind":"payment_refund","account_id":"',p_destination,'","channel":"',refund_channel,'","source_id":"',doc_value,
                                '","parent":{"payment_id":"',p_payment,'","subscriber_id":"',subscriber_value,
                                '","refund_ledger_hash":"',refund_ledger_hash,'","reason":',JSON_QUOTE(p_reason),
                                '},"source_actor":"',p_actor,'","posted_by":"',p_actor,'","amount_minor":"',-p_minor,
                                '","effective_on":"',p_day,'","reference":',JSON_QUOTE(p_reference),
                                ',"evidence":',JSON_QUOTE(p_evidence),',"currency":"YER"}');
                            SET transfer_out_leg=CONCAT('{"source_type":"ledger_transaction","source_id":"',transfer_out,
                                '","leg":"subscriber","amount_minor":"',-p_minor,'","currency":"YER","source_hash":"',refund_ledger_hash,'"}');
                            SET transfer_in_leg=CONCAT('{"source_type":"treasury_posting","source_id":"',refund_posting,
                                '","leg":"treasury","amount_minor":"',-p_minor,'","currency":"YER","source_hash":"',SHA2(transfer_in_bytes,256),'"}');
                            SET transfer_registry=CONCAT('{"format":1,"operation_uuid":"',refund_uuid,'","scope":"water","period_id":',p_period,
                                ',"effective_on":"',p_day,'","epoch":',transfer_epoch,',"version":',transfer_version,',"legs":[',
                                transfer_out_leg,',',transfer_in_leg,']}');
                            CALL financial_record_operation(refund_uuid,'water',p_period,p_day,transfer_epoch,transfer_version,
                                DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(transfer_registry,256),transfer_registry);
                            RELEASE SAVEPOINT water_receipt_correction;
                            SELECT doc_value AS atomic_refund_id,transfer_revision_from AS allocation_revision;
                            LEAVE main;
                        END IF;
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incident refund requires atomic batch';
                    ELSE
                        IF NOT COALESCE(p_destination > 0 AND p_destination <> subscriber_value
                            AND p_day = DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)), 0)
                            OR p_minor IS NOT NULL OR p_method IS NOT NULL
                            OR NOT COALESCE(REGEXP_LIKE(p_reference,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c'),0)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_reference FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id = p_destination AND deleted_at IS NULL FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM payment_refunds WHERE payment_id = p_payment FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_bank_collections WHERE payment_id = p_payment FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt transfer destination invalid';
                        END IF;
                        SELECT sync_uuid INTO transfer_source_uuid FROM payments WHERE id=p_payment FOR UPDATE;
                        SELECT fence_epoch INTO transfer_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO transfer_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                        IF NOT COALESCE(JSON_LENGTH(transfer_document)=16 AND JSON_CONTAINS(transfer_document,JSON_OBJECT(
                            'operation','receipt_transfer','scope','water','currency','YER','actor_id',p_actor,
                            'receipt_id',p_payment,'from_subscriber_id',subscriber_value,'to_subscriber_id',p_destination,
                            'amount_minor',CAST(amount_value*100 AS SIGNED),'source_uuid',transfer_source_uuid,
                            'operation_uuid',p_reference,'effective_on',CAST(p_day AS CHAR),'reason',p_reason,'evidence',p_evidence,
                            'period_id',p_period,'period_version',transfer_version,'fence_epoch',transfer_epoch)),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt transfer independent permit mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(source_ticket,'receipt_transfer',p_actor,p_period,SHA2(source_payload,256));
                        INSERT INTO payment_account_transfers (payment_id, from_subscriber_id, to_subscriber_id, approved_by,
                            amount, reason, evidence, created_at, updated_at)
                        VALUES (p_payment, subscriber_value, p_destination, p_actor, amount_value, p_reason, p_evidence, p_recorded, p_recorded);
                        SET doc_value=LAST_INSERT_ID();
                        SET transfer_from=subscriber_value;
                        SET transfer_to=p_destination;
                        SET transfer_payment=p_payment;
                        SET transfer_reason=p_reason;
                        SET transfer_evidence=p_evidence;
                        SET transfer_minor=CAST(amount_value*100 AS SIGNED);
                        SELECT id INTO transfer_original FROM transactions WHERE HEX(reference_type)='__PAYMENT_TYPE__'
                            AND reference_id=p_payment AND type='payment' AND deleted_at IS NULL FOR UPDATE;
                        SELECT receipt_number INTO transfer_number FROM payments WHERE id=p_payment FOR UPDATE;
                        CALL financial_apply_source_ledger('payment_reversal',p_payment,
                            CONCAT('عكس الحركة المالية رقم ',transfer_original),p_recorded,p_period);
                        CALL financial_apply_source_ledger('payment_transfer_in',doc_value,
                            CONCAT('تصحيح تخصيص سند ',transfer_number),p_recorded,p_period);
                        IF meter_value IS NOT NULL THEN
                            CALL financial_refresh_meter_balance(meter_value,p_period);
                        ELSE
                            CALL financial_refresh_subscriber_balance(transfer_from,p_period);
                        END IF;
                        CALL financial_refresh_subscriber_balance(transfer_to,p_period);
                        -- Both account snapshots and invoice projections share the correction savepoint.
                        WHILE transfer_pass<2 DO
                            SET transfer_account=IF(transfer_pass=0,transfer_from,transfer_to);
                            CALL financial_derive_receipt_allocation(transfer_account,transfer_allocation);
                            SET transfer_hash=NULL;
                            SELECT allocation_hash INTO transfer_hash FROM payment_allocation_revisions
                                WHERE subscriber_id=transfer_account ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                            IF transfer_hash IS NULL OR BINARY transfer_hash<>BINARY SHA2(transfer_allocation,256) THEN
                                CALL financial_persist_allocation_snapshot(transfer_account,p_period,transfer_allocation,p_recorded,TRUE);
                                IF transfer_pass=0 THEN
                                    SELECT id INTO transfer_revision_from FROM payment_allocation_revisions
                                        WHERE subscriber_id=transfer_account ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                                ELSE
                                    SELECT id INTO transfer_revision_to FROM payment_allocation_revisions
                                        WHERE subscriber_id=transfer_account ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                                END IF;
                            END IF;
                            SET transfer_invoice=0;
                            transfer_invoice_loop: LOOP
                                SELECT MIN(id) INTO transfer_next_invoice FROM invoices WHERE subscriber_id=transfer_account
                                    AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') AND id>transfer_invoice;
                                IF transfer_next_invoice IS NULL THEN LEAVE transfer_invoice_loop; END IF;
                                SET transfer_invoice=transfer_next_invoice;
                                CALL financial_apply_invoice_projection(p_period,transfer_invoice,'allocation',NULL,NULL,p_day,p_recorded);
                                CALL financial_apply_invoice_projection(p_period,transfer_invoice,'status',NULL,NULL,p_day,p_recorded);
                            END LOOP;
                            SET transfer_pass=transfer_pass+1;
                        END WHILE;
                        SELECT id INTO transfer_out FROM transactions WHERE HEX(reference_type)='__PAYMENT_TYPE__'
                            AND reference_id=p_payment AND type='payment_reversal' AND deleted_at IS NULL FOR UPDATE;
                        SELECT id INTO transfer_in FROM transactions WHERE HEX(reference_type)='__TRANSFER_TYPE__'
                            AND reference_id=doc_value AND type='payment_transfer_in' AND deleted_at IS NULL FOR UPDATE;
                        SELECT fence_epoch INTO transfer_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO transfer_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                        SET transfer_out_bytes=CONCAT('{"format":1,"transaction_id":"',transfer_out,
                            '","subscriber_id":"',transfer_from,'","original_meter_id":',
                            IF(COALESCE(meter_value,retired_value) IS NULL,'null',JSON_QUOTE(CAST(COALESCE(meter_value,retired_value) AS CHAR))),
                            ',"posting_type":"payment_reversal","reference_type":',JSON_QUOTE(CONVERT(UNHEX('__PAYMENT_TYPE__') USING utf8mb4)),
                            ',"reference_id":"',p_payment,'","amount_minor":"',-transfer_minor,'","currency":"YER"}');
                        SET transfer_in_bytes=CONCAT('{"format":1,"transaction_id":"',transfer_in,
                            '","subscriber_id":"',transfer_to,'","original_meter_id":null,"posting_type":"payment_transfer_in","reference_type":',
                            JSON_QUOTE(CONVERT(UNHEX('__TRANSFER_TYPE__') USING utf8mb4)),
                            ',"reference_id":"',doc_value,'","amount_minor":"',transfer_minor,'","currency":"YER"}');
                        SET transfer_out_leg=CONCAT('{"source_type":"ledger_transaction","source_id":"',transfer_out,
                            '","leg":"subscriber","amount_minor":"',-transfer_minor,'","currency":"YER","source_hash":"',SHA2(transfer_out_bytes,256),'"}');
                        SET transfer_in_leg=CONCAT('{"source_type":"ledger_transaction","source_id":"',transfer_in,
                            '","leg":"subscriber","amount_minor":"',transfer_minor,'","currency":"YER","source_hash":"',SHA2(transfer_in_bytes,256),'"}');
                        SET transfer_registry=CONCAT('{"format":1,"operation_uuid":"',p_reference,'","scope":"water","period_id":',p_period,
                            ',"effective_on":"',p_day,'","epoch":',transfer_epoch,',"version":',transfer_version,',"legs":[',
                            IF(BINARY CONCAT(transfer_out,'|')<BINARY CONCAT(transfer_in,'|'),
                                CONCAT(transfer_out_leg,',',transfer_in_leg),CONCAT(transfer_in_leg,',',transfer_out_leg)),']}');
                        CALL financial_record_operation(p_reference,'water',p_period,p_day,transfer_epoch,transfer_version,
                            DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(transfer_registry,256),transfer_registry);
                        SELECT COALESCE(SUM(amount*100),0) INTO transfer_from_balance FROM transactions
                            WHERE subscriber_id=transfer_from AND deleted_at IS NULL FOR UPDATE;
                        SELECT COALESCE(SUM(amount*100),0) INTO transfer_to_balance FROM transactions
                            WHERE subscriber_id=transfer_to AND deleted_at IS NULL FOR UPDATE;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'payment.account_transferred',CONVERT(UNHEX('__TRANSFER_TYPE__') USING utf8mb4),CAST(doc_value AS CHAR),
                            JSON_OBJECT('from',CAST((transfer_from_balance+amount_value*100)/100 AS DECIMAL(65,2)),
                                'to',CAST((transfer_to_balance-amount_value*100)/100 AS DECIMAL(65,2)),
                                'from_minor',CAST(transfer_from_balance+amount_value*100 AS SIGNED),'to_minor',CAST(transfer_to_balance-amount_value*100 AS SIGNED)),
                            JSON_OBJECT('from',CAST(transfer_from_balance/100 AS DECIMAL(65,2)),
                                'to',CAST(transfer_to_balance/100 AS DECIMAL(65,2)),
                                'from_minor',CAST(transfer_from_balance AS SIGNED),'to_minor',CAST(transfer_to_balance AS SIGNED),
                                'payment_id',CAST(transfer_payment AS SIGNED),'from_subscriber_id',CAST(transfer_from AS SIGNED),
                                'to_subscriber_id',CAST(transfer_to AS SIGNED),'amount',CAST(amount_value AS CHAR),
                                'reason',transfer_reason,'evidence',transfer_evidence,'out_transaction_id',CAST(transfer_out AS SIGNED),
                                'in_transaction_id',CAST(transfer_in AS SIGNED),'cash_movement',JSON_EXTRACT('false','$')),
                            'api',p_recorded,p_recorded,p_recorded);
                        RELEASE SAVEPOINT water_receipt_correction;
                        SELECT doc_value AS atomic_transfer_id,transfer_revision_from AS from_revision,transfer_revision_to AS to_revision;
                        LEAVE main;
                    END IF;
                    SET doc_value = LAST_INSERT_ID();
                    RELEASE SAVEPOINT water_receipt_correction;
                    SELECT doc_value AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, [
            '__CASH_WATERMARK__' => CashRefundPermitIssuer::watermarkSql(),
            '__PAYMENT_TYPE__' => strtoupper(bin2hex(Payment::class)),
            '__REFUND_TYPE__' => strtoupper(bin2hex(PaymentRefund::class)),
            '__TRANSFER_TYPE__' => strtoupper(bin2hex(PaymentAccountTransfer::class)),
            '__USER_TYPE__' => strtoupper(bin2hex(\App\Models\User::class)),
        ]));
    }

    public function proveTransfer(PaymentAccountTransfer $transfer, int $actor, string $uuid): \App\Models\AuditEvent
    {
        $context = FinancialWriteGate::currentContext();
        return \App\Models\AuditEvent::query()->findOrFail($this->call([
            $context['period_id'], 'prove_transfer', $transfer->id, $actor, null, null, $uuid, null,
            $context['effective_on'], 'Account transfer proof', 'Registered transfer evidence', now()->utc()->format('Y-m-d H:i:s'),
        ]));
    }

    public function proveCompletedRefund(PaymentRefund $refund, int $account, string $uuid, int $reviewer, string $confirmation): void
    {
        $context = FinancialWriteGate::currentContext();
        $this->call([$context['period_id'], 'prove_refund', $refund->id, $reviewer, $account, null,
            $uuid, null, $context['effective_on'], 'Completed refund proof', $confirmation, now()->utc()->format('Y-m-d H:i:s')]);
    }

    public static function signedBatchState(array $binding): array
    {
        FinancialWriteGate::currentContext();
        $margins=[];
        foreach ($binding['sources'] as $member) {
            if ($member['classification']!=='posting_required') continue;
            $request=DB::table('audit_events')->where('event',CompletedCashRefundRequest::EVENT)
                ->where('entity_id',$member['operation_uuid'])->lockForUpdate()->sole();
            $intent=json_decode($request->after,true,512,JSON_THROW_ON_ERROR);
            $subscriber=DB::table('payments')->where('id',$intent['payment_id'])->lockForUpdate()->sole()->subscriber_id;
            $accounts=DB::table('held_cash_active_releases as a')->join('treasury_held_cash_credits as c','c.id','=','a.credit_id')
                ->where('c.subscriber_id',$subscriber)->select('a.treasury_account_id')->orderBy('a.treasury_account_id')
                ->lockForUpdate()->get()->pluck('treasury_account_id')->unique();
            foreach ($accounts as $account) {
                $margins['a'.(int)$account]=app(ActiveHeldCashRelease::class)->currentLiquidity((int)$account)['margin_minor'];
            }
        }
        ksort($margins,SORT_STRING);
        return ['margins'=>(object)$margins,'watermark'=>json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,true,512,JSON_THROW_ON_ERROR)];
    }

    public static function signedBatchPayload(int $accountId, int $countId, array $ids, array $binding,
        string $confirmation, string $date, ?array $state=null): string
    {
        ksort($ids);
        $body = json_encode(['ids' => json_encode($ids, JSON_THROW_ON_ERROR),
            'binding' => json_encode($binding, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
        $payload=[$accountId,$countId,$date,$body,$confirmation];
        if ($state!==null) $payload[]=$state;
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    public function approveSignedRefundBatch(int $accountId, int $countId, int $actor,
        array $ids, array $binding, string $confirmation, ?string $permit = null): \App\Models\AuditEvent
    {
        if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/', $permit)) {
            throw new \DomainException('completed_refund_independent_verification_required');
        }
        $context = FinancialWriteGate::currentContext();
        $payload = self::signedBatchPayload($accountId, $countId, $ids, $binding, $confirmation, $context['effective_on'],self::signedBatchState($binding));
        $revisionBefore=(int) DB::table('payment_allocation_revisions')->max('id');
        $envelope = json_encode(['permit' => $permit, 'payload' => $payload], JSON_THROW_ON_ERROR);
        try {
            FinancialWriteGate::requireConfiguredRuntimeContext();
            $statement=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',',array_fill(0,12,'?')).')');
            $id=null;
            try {
                $statement->execute([$context['period_id'],'approve_batch',$countId,$actor,$accountId,null,
                    'signed settlement',null,$context['effective_on'],$envelope,$confirmation,now()->utc()->format('Y-m-d H:i:s')]);
                do {
                    if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                        if (array_key_exists('batch_approval_id',$row)) $id=(int)$row['batch_approval_id'];
                    }
                } while ($statement->nextRowset());
            } finally {
                $statement->closeCursor();
            }
            $group=\App\Models\AuditEvent::query()->findOrFail($id);
            foreach ($binding['sources'] as $member) {
                if ($member['classification']!=='posting_required') continue;
                $uuid=$member['operation_uuid'];
                $op=DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->lockForUpdate()->sole();
                FinancialWriteGate::recordRegistryWrite($context,$uuid,$op->payload_hash,2);
            }
            foreach (DB::table('payment_allocation_revisions')->where('id','>',$revisionBefore)->orderBy('id')->lockForUpdate()->get() as $revision) {
                FinancialWriteGate::recordAllocationRevision((int)$revision->id);
            }
            return $group;
        } catch (\Throwable $error) {
            throw new \DomainException('completed_refund_batch_permit_rejected',0,$error);
        }
    }

    /** The same bytes are generated by the independent issuer and executor. */
    public static function sourceAttestationPayload(\App\Models\AuditEvent $proposal, \App\Models\AuditEvent $document,
        \App\Models\AuditEvent $review, string $uuid, array $proof, string $date): string
    {
        $proposalProof = $proposal->after;
        $documentProof = $document->after;
        $reviewProof = $review->after;
        ksort($proposalProof);
        ksort($documentProof);
        ksort($reviewProof);
        $binding = json_encode([
            'proposal' => json_encode($proposalProof, JSON_THROW_ON_ERROR),
            'document' => json_encode($documentProof, JSON_THROW_ON_ERROR),
            'digest' => $documentProof['sha256'],
            'review' => json_encode($reviewProof, JSON_THROW_ON_ERROR),
            'statement' => CompletedCashRefundRequest::sourceStatement($documentProof, $proof['issuer'], $proof['source_reference']),
            'issuer' => $proof['issuer'], 'source_reference' => $proof['source_reference'],
            'signature' => $proof['signature'], 'key_fingerprint' => $proof['public_key_sha256'],
        ], JSON_THROW_ON_ERROR);
        return json_encode([(int) $proposal->id, (int) $document->id, $documentProof['byte_count'],
            $uuid, $documentProof['document_reference'], $date, $binding, $proof['substantive_review']], JSON_THROW_ON_ERROR);
    }

    public function attestRefundSource(\App\Models\AuditEvent $proposal, \App\Models\AuditEvent $document,
        \App\Models\AuditEvent $review, int $actor, string $uuid, array $proof, ?string $permit = null): \App\Models\AuditEvent
    {
        if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/', $permit)) {
            throw new \DomainException('completed_refund_independent_verification_required');
        }
        $context = FinancialWriteGate::currentContext();
        $payload = self::sourceAttestationPayload($proposal, $document, $review, $uuid, $proof, $context['effective_on']);
        $binding = json_encode(['permit' => $permit, 'payload' => $payload], JSON_THROW_ON_ERROR);
        try {
            return \App\Models\AuditEvent::query()->findOrFail($this->call([
                $context['period_id'], 'attest_source', $proposal->id, $actor,
                $document->id, $document->after['byte_count'], $uuid, $document->after['document_reference'],
                $context['effective_on'], $binding, $proof['substantive_review'], now()->utc()->format('Y-m-d H:i:s'),
            ]));
        } catch (\Throwable) {
            // PDO exceptions may contain a raw capability. Never propagate them.
            throw new \DomainException('completed_refund_source_permit_rejected');
        }
    }

    public static function documentAuthority(string $kind,int $actor,int $target,string $binding,array $proof,
        ?string $permit,?int $verifier): string
    {
        $context=FinancialWriteGate::currentContext();
        $operation='refund_doc_'.$kind;
        $payload=CashRefundPermitIssuer::payload(['operation'=>$operation,'scope'=>'water','currency'=>'YER',
            'actor_id'=>$actor,'period_id'=>$context['period_id'],'period_version'=>$context['version'],
            'fence_epoch'=>$context['epoch'],'effective_on'=>$context['effective_on'],'target_id'=>$target,
            'binding'=>$binding,'document'=>$proof]);
        if ($verifier!==null) return app(RefundSourcePermitIssuer::class)->issueLocked($verifier,$actor,$context['period_id'],$payload,$operation);
        if (!is_string($permit) || !preg_match('/\A[0-9a-f]{64}\z/',$permit)) {
            throw new \DomainException('refund_document_independent_permit_required');
        }
        return json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR);
    }

    public static function documentBinding(\App\Models\AuditEvent $proposal,string $bytes,?\App\Models\AuditEvent $document=null): string
    {
        $proposalProof=$proposal->after;
        ksort($proposalProof);
        $documentProof=$document?->after;
        if ($documentProof!==null) ksort($documentProof);
        return json_encode(['proposal'=>json_encode($proposalProof,JSON_THROW_ON_ERROR),
            'document'=>$documentProof===null?null:json_encode($documentProof,JSON_THROW_ON_ERROR),
            'digest'=>hash('sha256',$bytes)],JSON_THROW_ON_ERROR);
    }

    public function refundDocument(\App\Models\AuditEvent $proposal, int $actor, string $uuid,
        string $reference, string $bytes, ?\App\Models\AuditEvent $document = null, ?string $confirmation = null,?string $authority=null): \App\Models\AuditEvent
    {
        $context = FinancialWriteGate::currentContext();
        $binding=$authority;
        return \App\Models\AuditEvent::query()->findOrFail($this->call([
            $context['period_id'], $document === null ? 'record_doc' : 'review_doc', $proposal->id, $actor,
            $document?->id, strlen($bytes), $uuid, $reference, $context['effective_on'], $binding,
            $confirmation ?? 'Record refund document', now()->utc()->format('Y-m-d H:i:s'),
        ]));
    }

    public static function revisionBinding(\App\Models\AuditEvent $previous,?string $groupHash): string
    {
        $predecessor=$previous->after;
        ksort($predecessor);
        return json_encode(['predecessor'=>json_encode($predecessor,JSON_THROW_ON_ERROR),
            'group_hash'=>$groupHash],JSON_THROW_ON_ERROR);
    }

    public function reviseCompletedRefund(int $requestId,string $uuid,int $actor,int $countId,
        string $classification,string $evidence,\App\Models\AuditEvent $previous,string $authority): \App\Models\AuditEvent
    {
        $context=FinancialWriteGate::currentContext();
        return \App\Models\AuditEvent::query()->findOrFail($this->call([
            $context['period_id'],'revise',$requestId,$actor,$countId,$previous->id,
            $uuid,$classification,$context['effective_on'],$authority,$evidence,now()->utc()->format('Y-m-d H:i:s'),
        ]));
    }

    public function reviseCompletedRefundGroup(int $accountId,int $actor,int $countId,string $authority,array $plans): array
    {
        $context=FinancialWriteGate::currentContext();
        $this->call([$context['period_id'],'revise_group',$accountId,$actor,$countId,null,
            'group renewal',null,$context['effective_on'],$authority,'Complete group renewal',now()->utc()->format('Y-m-d H:i:s')]);
        $ids=[];
        foreach ($plans as $plan) {
            $proof=$plan['proof'];
            $uuid=$proof['operation_uuid'];
            $row=\App\Models\AuditEvent::query()->where('event','financial.completed_cash_refund_resolution_revised')
                ->where('entity_id',$uuid.':'.$countId)->lockForUpdate()->sole();
            $actual=$row->after;
            if (!is_array($actual) || count($actual)!==count($proof) || (int)$row->actor_user_id!==$actor) {
                throw new \DomainException('completed_refund_group_revision_evidence');
            }
            foreach ($proof as $key=>$value) {
                if (!array_key_exists($key,$actual) || $actual[$key]!==$value) {
                    throw new \DomainException('completed_refund_group_revision_evidence');
                }
            }
            FinancialWriteGate::recordRefundDocument($row);
            $ids[$uuid]=(int)$row->id;
        }
        return $ids;
    }

    public function proposeCompletedRefund(int $requestId, string $uuid, int $actor, int $countId,
        string $classification, string $evidence,string $authority): \App\Models\AuditEvent
    {
        $context = FinancialWriteGate::currentContext();
        return \App\Models\AuditEvent::query()->findOrFail($this->call([
            $context['period_id'], 'propose', $requestId, $actor, $countId, null,
            $uuid, $classification, $context['effective_on'], $authority, $evidence,
            now()->utc()->format('Y-m-d H:i:s'),
        ]));
    }

    public function closeCompletedRefund(int $requestId, string $uuid, int $actor, string $decision, string $reason,string $authority): \App\Models\AuditEvent
    {
        $context = FinancialWriteGate::currentContext();
        return \App\Models\AuditEvent::query()->findOrFail($this->call([
            $context['period_id'], 'close_request', $requestId, $actor, null, null,
            $uuid, $decision, $context['effective_on'], $authority, $reason,
            now()->utc()->format('Y-m-d H:i:s'),
        ]));
    }

    public function requestCompletedRefund(array $intent,string $authority): \App\Models\AuditEvent
    {
        $context = FinancialWriteGate::currentContext();
        return \App\Models\AuditEvent::query()->findOrFail($this->call([
            $context['period_id'], 'request', $intent['payment_id'], $intent['requested_by'], $intent['account_id'],
            \App\Support\FinancialAmount::parse($intent['amount'])->minor,
            $intent['operation_uuid'], $intent['reference'], $intent['date'], $authority, $intent['evidence'],
            now()->utc()->format('Y-m-d H:i:s'),
        ]));
    }

    public function refund(PaymentRefund $expected, GatedRefundWriter $writer, ?int $accountId=null, ?string $uuid=null, ?string $permit=null): PaymentRefund
    {
        $expected->assertGatedWriter($writer);
        $context = FinancialWriteGate::currentContext();
        if ($expected->method==='bank_transfer' || ($expected->method==='treasury_cash'
            && ! $writer->allowsCompletedCashPosting($expected,(int)$accountId,(int)$expected->recorded_by))) {
            FinancialWriteGate::requireConfiguredRuntimeContext();
            if ($accountId===null || $uuid===null) throw new \DomainException('bank_refund_atomic_context_required');
            if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/',$permit)) {
                throw new \DomainException('bank_refund_independent_permit_required');
            }
            $issuer=$expected->method==='bank_transfer' ? BankRefundPermitIssuer::class : CashRefundPermitIssuer::class;
            $document=app($issuer)->locked(
                \App\Models\User::query()->findOrFail($expected->recorded_by),(int) $expected->payment_id,
                $accountId,\App\Support\FinancialAmount::parse($expected->amount)->minor,$expected->disbursement_reference,
                $expected->disbursed_on->toDateString(),$uuid,$expected->reason,$expected->evidence);
            $envelope=json_encode(['permit'=>$permit,'payload'=>$issuer::payload($document)],JSON_THROW_ON_ERROR);
            $statement=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',',array_fill(0,12,'?')).')');
            $result=null;
            try {
                $statement->execute([$context['period_id'],'refund',$expected->payment_id,$expected->recorded_by,$accountId,
                    \App\Support\FinancialAmount::parse($expected->amount)->minor,$expected->disbursement_reference,$expected->method,
                    $expected->disbursed_on->toDateString(),$envelope,
                    $expected->evidence,now()->utc()->format('Y-m-d H:i:s')]);
                do {
                    if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                        if (array_key_exists('atomic_refund_id',$row)) $result=$row;
                    }
                } while ($statement->nextRowset());
            } catch (\PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0)===1644 && in_array($error->errorInfo[2] ?? '',[
                    'Bank refund independent permit mismatch','Cash refund liquidity permit stale or invalid',
                    'Cash refund reinstatement liquidity insufficient','Financial permit missing, expired, used or mismatched'],true)) {
                    throw new \DomainException('bank_refund_independent_permit_rejected',0,$error);
                }
                throw $error;
            } finally {
                $statement->closeCursor();
            }
            $actual=PaymentRefund::query()->findOrFail((int) ($result['atomic_refund_id'] ?? 0));
            $this->verify($actual,$expected,['payment_id','subscriber_id','recorded_by']);
            if ($actual->disbursed_on->toDateString()!==$expected->disbursed_on->toDateString()
                || $actual->disbursement_reference!==$expected->disbursement_reference || $actual->method!==$expected->method) {
                throw new \DomainException('receipt_correction_result_mismatch');
            }
            if ((int) ($result['allocation_revision'] ?? 0)>0) FinancialWriteGate::recordAllocationRevision((int) $result['allocation_revision']);
            $operation=DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->lockForUpdate()->sole();
            FinancialWriteGate::recordRegistryWrite($context,$uuid,$operation->payload_hash,2);
            return $actual;
        }
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $statement=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',',array_fill(0,12,'?')).')');
        $id=null;
        try {
            $statement->execute([
                $context['period_id'],'refund',$expected->payment_id,$expected->recorded_by,null,
                \App\Support\FinancialAmount::parse($expected->amount)->minor,
                $expected->disbursement_reference,$expected->method,$expected->disbursed_on->toDateString(),
                $writer->signedIncidentEnvelope($expected,(int)$accountId,(string)$uuid),$expected->evidence,now()->utc()->format('Y-m-d H:i:s'),
            ]);
            do {
                if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (array_key_exists('cash_refund_id',$row)) $id=(int)$row['cash_refund_id'];
                }
            } while ($statement->nextRowset());
        } finally {
            $statement->closeCursor();
        }
        $actual=PaymentRefund::query()->findOrFail($id);
        $this->verify($actual, $expected, ['payment_id', 'subscriber_id', 'recorded_by']);
        if ($actual->disbursed_on->toDateString() !== $expected->disbursed_on->toDateString()
            || $actual->disbursement_reference !== $expected->disbursement_reference || $actual->method !== $expected->method) {
            throw new \DomainException('receipt_correction_result_mismatch');
        }
        return $actual;
    }

    public function transfer(PaymentAccountTransfer $expected, GatedInvoiceTransferWriter $writer, string $uuid, ?string $permit): PaymentAccountTransfer
    {
        $expected->assertGatedWriter($writer);
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/',$permit)) {
            throw new \DomainException('receipt_transfer_independent_permit_required');
        }
        $document=app(ReceiptTransferPermitIssuer::class)->locked(
            \App\Models\User::query()->findOrFail($expected->approved_by),(int) $expected->payment_id,
            (int) $expected->to_subscriber_id,$uuid,$expected->reason,$expected->evidence);
        $envelope=json_encode(['permit'=>$permit,'payload'=>ReceiptTransferPermitIssuer::payload($document)],JSON_THROW_ON_ERROR);
        $statement=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',',array_fill(0,12,'?')).')');
        $result=null;
        try {
            $statement->execute([$context['period_id'],'transfer',$expected->payment_id,$expected->approved_by,
                $expected->to_subscriber_id,null,$uuid,null,$context['effective_on'],
                $envelope,$expected->evidence,now()->utc()->format('Y-m-d H:i:s')]);
            do {
                if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (array_key_exists('atomic_transfer_id',$row)) $result=$row;
                }
            } while ($statement->nextRowset());
        } catch (\PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0)===1644 && in_array($error->errorInfo[2] ?? '',[
                'Receipt transfer independent permit mismatch','Financial permit missing, expired, used or mismatched'],true)) {
                throw new \DomainException('receipt_transfer_independent_permit_rejected',0,$error);
            }
            throw $error;
        } finally {
            $statement->closeCursor();
        }
        $actual=PaymentAccountTransfer::query()->findOrFail((int) ($result['atomic_transfer_id'] ?? 0));
        $this->verify($actual,$expected,['payment_id','from_subscriber_id','to_subscriber_id','approved_by']);
        foreach (['from_revision','to_revision'] as $key) {
            if ((int) ($result[$key] ?? 0)>0) FinancialWriteGate::recordAllocationRevision((int) $result[$key]);
        }
        $operation=DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite($context,$uuid,$operation->payload_hash,2);
        return $actual;
    }

    private function call(array $parameters): int
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',', array_fill(0, 12, '?')).')');
        try {
            $statement->execute($parameters);
            return (int) $statement->fetchColumn();
        } catch (\PDOException $error) {
            if (in_array($parameters[1],['request','close_request','propose','record_doc','review_doc','revise','revise_group'],true)) {
                throw new \DomainException('refund_document_permit_rejected',0,$error);
            }
            throw $error;
        } finally {
            $statement->closeCursor();
        }
    }

    private function verify(PaymentRefund|PaymentAccountTransfer $actual, PaymentRefund|PaymentAccountTransfer $expected, array $ids): void
    {
        foreach ($ids as $field) {
            if ((int) $actual->$field !== (int) $expected->$field) throw new \DomainException('receipt_correction_result_mismatch');
        }
        foreach (['amount', 'reason', 'evidence'] as $field) {
            if ($actual->$field !== $expected->$field) throw new \DomainException('receipt_correction_result_mismatch');
        }
    }
}
