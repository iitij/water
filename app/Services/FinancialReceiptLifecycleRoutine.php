<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/** Fixed receipt lifecycle transitions. Existing database audit/reversal
 * triggers and the outer gate remain mandatory. This is a source-constrained
 * procedure, not independent authorization of the entire void operation. */
final class FinancialReceiptLifecycleRoutine
{
    public const NAME = 'financial_transition_receipt';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Receipt lifecycle routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_id BIGINT UNSIGNED, IN p_action VARCHAR(16),
             IN p_actor BIGINT UNSIGNED, IN p_reason TEXT, IN p_notes TEXT,
             IN p_via VARCHAR(16), IN p_stamp DATETIME, IN p_updated DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER main: BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE source_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE session_id_value BIGINT UNSIGNED;
                DECLARE requester_value BIGINT UNSIGNED;
                DECLARE request_reason_value TEXT;
                DECLARE requested_value DATETIME;
                DECLARE voided_value DATETIME;
                DECLARE voider_value BIGINT UNSIGNED;
                DECLARE via_value VARCHAR(32);
                DECLARE decided_value DATETIME;
                DECLARE minor_value BIGINT;
                DECLARE threshold_value TEXT DEFAULT '0';
                DECLARE threshold_minor DECIMAL(65,0);
                DECLARE receipt_number_value VARCHAR(255);
                DECLARE invoice_value BIGINT UNSIGNED;
                DECLARE meter_value BIGINT UNSIGNED;
                DECLARE subscriber_value BIGINT UNSIGNED;
                DECLARE retired_meter_value BIGINT UNSIGNED;
                DECLARE void_reason_value TEXT;
                DECLARE intent_request_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE audit_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE gated_audit_id BIGINT UNSIGNED DEFAULT NULL;
                SAVEPOINT water_receipt_lifecycle;
                ROLLBACK TO SAVEPOINT water_receipt_lifecycle;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_receipt_lifecycle;
                        RELEASE SAVEPOINT water_receipt_lifecycle;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_id > 0 AND p_actor > 0 AND p_stamp IS NOT NULL AND p_updated IS NOT NULL
                        AND BINARY p_action IN (BINARY 'request', BINARY 'void', BINARY 'approve', BINARY 'reject', BINARY 'prove_intent'), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt transition invalid';
                    END IF;
                    SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO locked_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND DATE(DATE_ADD(p_stamp, INTERVAL 3 HOUR)) >= start_on
                        AND DATE(DATE_ADD(p_stamp, INTERVAL 3 HOUR)) < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuance_id FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    SELECT id, cash_session_id, void_requested_by, void_request_reason, void_requested_at,
                        voided_at, voided_by, voided_via, void_decided_at, amount * 100, receipt_number, invoice_id, meter_id, subscriber_id, retired_meter_id, void_reason
                        INTO source_id, session_id_value, requester_value, request_reason_value, requested_value,
                        voided_value, voider_value, via_value, decided_value, minor_value, receipt_number_value, invoice_value, meter_value, subscriber_value, retired_meter_value, void_reason_value
                        FROM payments WHERE id = p_id AND deleted_at IS NULL AND payment_method = 'cash' FOR UPDATE;
                    IF locked_scope IS NULL OR locked_period IS NULL OR issuance_id IS NULL OR source_id IS NULL
                        OR minor_value <= 0 OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payment_account_transfers WHERE payment_id = p_id FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payment_refunds WHERE payment_id = p_id FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM closed_cash_corrections WHERE duplicate_of_id = p_id FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE payment_id = p_id AND status = 'approved' FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_bank_collections WHERE payment_id = p_id FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM transactions x JOIN financial_posting_events e
                            ON e.source_type = 'ledger_transaction' AND e.leg = 'subscriber' AND e.scope_key = 'water'
                            AND BINARY e.source_id = BINARY CAST(x.id AS CHAR)
                            WHERE x.reference_id = p_id AND HEX(x.reference_type) = '__PAYMENT_TYPE__'
                            AND x.type = 'payment' AND x.deleted_at IS NULL AND x.amount * 100 = minor_value
                            AND e.amount_minor = minor_value FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt transition source invalid';
                    END IF;
                    -- These are the same operation permissions used by the
                    -- existing writer. The caller still cannot prove its own identity.
                    IF NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                        WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                        AND BINARY r.guard_name = BINARY 'web' AND r.name IN ('super_admin','admin') FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name = BINARY 'web'
                            AND ((BINARY p_action IN (BINARY 'request', BINARY 'prove_intent') OR (BINARY p_action = BINARY 'void' AND BINARY p_via = BINARY 'gated'))
                                AND q.name IN ('Void:Payment','void_payment')
                                OR (BINARY p_action IN (BINARY 'approve', BINARY 'reject') OR (BINARY p_action = BINARY 'void' AND BINARY p_via = BINARY 'approval'))
                                AND q.name IN ('payments.void.approve','Approve:Payment','approve_payment'))
                            AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id = q.id
                                AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')
                                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions r ON r.role_id = m.role_id
                                    WHERE r.permission_id = q.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')) FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt transition actor invalid';
                    END IF;
                    IF BINARY p_action = BINARY 'prove_intent' THEN
                        IF NOT COALESCE(REGEXP_LIKE(p_notes,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                            AND CHAR_LENGTH(TRIM(p_reason)) BETWEEN 10 AND 1000 AND p_via IS NULL,0)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.void_intent'
                                AND BINARY a.entity_id=BINARY p_notes FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt intent invalid';
                        END IF;
                        IF voided_value IS NULL THEN
                            IF NOT COALESCE(requested_value IS NOT NULL AND requester_value=p_actor AND decided_value IS NULL
                                AND BINARY request_reason_value=BINARY p_reason,0)
                                OR EXISTS (SELECT 1 FROM financial_posting_operations o WHERE BINARY o.operation_uuid=BINARY p_notes FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt intent pending source invalid';
                            END IF;
                            SELECT id INTO intent_request_id FROM audit_events a WHERE a.event='financial.void_request_gated'
                                AND HEX(a.entity_type)='__PAYMENT_TYPE__' AND BINARY a.entity_id=BINARY CAST(p_id AS CHAR)
                                AND a.actor_user_id=p_actor AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.reason'))=BINARY p_reason
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.requested_at'))=BINARY CAST(requested_value AS CHAR)
                                ORDER BY id DESC LIMIT 1 FOR UPDATE;
                            IF intent_request_id IS NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt intent request proof missing';
                            END IF;
                        ELSE
                            IF NOT COALESCE(voider_value=p_actor AND BINARY via_value=BINARY 'gated'
                                AND BINARY void_reason_value=BINARY p_reason,0)
                                OR NOT EXISTS (SELECT 1 FROM transactions t JOIN financial_posting_events e
                                    ON e.source_type='ledger_transaction' AND e.leg='subscriber' AND e.scope_key='water'
                                    AND BINARY e.source_id=BINARY CAST(t.id AS CHAR) AND e.amount_minor=-minor_value
                                    JOIN financial_posting_operations o ON BINARY o.operation_uuid=BINARY e.operation_uuid
                                    AND o.scope_key='water' AND o.period_id=p_period
                                    WHERE BINARY o.operation_uuid=BINARY p_notes AND t.reference_id=p_id
                                    AND HEX(t.reference_type)='__PAYMENT_TYPE__' AND t.type='payment_reversal'
                                    AND t.deleted_at IS NULL AND t.amount*100=-minor_value AND t.subscriber_id=subscriber_value
                                    AND t.meter_id <=> meter_value AND t.retired_meter_id <=> retired_meter_value FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt intent reversal proof missing';
                            END IF;
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.void_intent','void_intent',p_notes,
                            JSON_OBJECT('payment_id',p_id,'reason',p_reason,'pending',JSON_EXTRACT(IF(voided_value IS NULL,'true','false'),'$'),
                                'request_id',intent_request_id),'gated',p_stamp,p_stamp,p_stamp);
                        SET audit_id=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_receipt_lifecycle;
                        SELECT audit_id, gated_audit_id;
                        LEAVE main;
                    END IF;
                    IF BINARY p_action = BINARY 'request' OR (BINARY p_action = BINARY 'void' AND BINARY p_via = BINARY 'gated') THEN
                        SELECT value INTO threshold_value FROM settings WHERE BINARY __KEY__ = BINARY 'void_approval_threshold' FOR UPDATE;
                        IF NOT COALESCE(REGEXP_LIKE(threshold_value, '^[0-9]{1,12}([.][0-9]{1,2})?$', 'c'), 0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt approval threshold invalid';
                        END IF;
                        SET threshold_minor = CAST(threshold_value AS DECIMAL(14,2)) * 100;
                    END IF;
                    IF BINARY p_action = BINARY 'request' THEN
                        IF voided_value IS NOT NULL OR requested_value IS NOT NULL
                            OR threshold_minor <= 0 OR minor_value < threshold_minor
                            OR NOT COALESCE(CHAR_LENGTH(TRIM(p_reason)) BETWEEN 10 AND 1000, 0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt request invalid';
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'payment.void_requested',CONVERT(UNHEX('__PAYMENT_TYPE__') USING utf8mb4),
                            CAST(p_id AS CHAR),JSON_OBJECT('receipt_number',receipt_number_value,'requested_at',CAST(p_stamp AS CHAR),
                                'amount',minor_value/100.00,'reason',p_reason,'threshold',threshold_minor/100.00,
                                'threshold_minor',CAST(threshold_minor AS SIGNED)),'gated',p_stamp,p_stamp,p_stamp);
                        SET audit_id=LAST_INSERT_ID();
                        UPDATE payments SET void_requested_at = p_stamp, void_requested_by = p_actor,
                            void_request_reason = p_reason, void_decision_notes = NULL, void_decided_by = NULL,
                            void_decided_at = NULL, updated_at = p_updated WHERE id = p_id;
                    ELSEIF BINARY p_action = BINARY 'void' THEN
                        IF voided_value IS NOT NULL OR NOT COALESCE(CHAR_LENGTH(TRIM(p_reason)) BETWEEN 10 AND 1000, 0)
                            OR NOT COALESCE((BINARY p_via = BINARY 'gated' AND requested_value IS NULL
                                AND (threshold_minor = 0 OR minor_value < threshold_minor))
                                OR (BINARY p_via = BINARY 'approval' AND requested_value IS NOT NULL
                                    AND requester_value <> p_actor AND BINARY request_reason_value = BINARY p_reason), 0)
                            OR NOT EXISTS (SELECT 1 FROM transactions t WHERE HEX(t.reference_type)='__PAYMENT_TYPE__'
                                AND t.reference_id=p_id AND t.type='payment_reversal' AND t.deleted_at IS NULL
                                AND t.subscriber_id=subscriber_value AND t.meter_id <=> meter_value
                                AND t.retired_meter_id <=> retired_meter_value AND t.amount*100=-minor_value
                                AND DATE(DATE_ADD(t.created_at, INTERVAL 3 HOUR))=DATE(DATE_ADD(p_stamp, INTERVAL 3 HOUR)) FOR UPDATE)
                            OR (session_id_value IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cash_sessions
                                WHERE id = session_id_value AND state = 'open' FOR UPDATE)) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt void invalid';
                        END IF;
                        UPDATE payments SET voided_at = p_stamp, voided_by = p_actor, void_reason = p_reason,
                            voided_via = p_via, updated_at = p_updated WHERE id = p_id;
                    ELSE
                        IF requested_value IS NULL OR requester_value IS NULL OR requester_value = p_actor
                            OR decided_value IS NOT NULL OR (p_notes IS NOT NULL AND CHAR_LENGTH(p_notes) > 1000)
                            OR NOT COALESCE((BINARY p_action = BINARY 'approve' AND voided_value IS NOT NULL
                                AND voider_value = p_actor AND BINARY via_value = BINARY 'approval')
                                OR (BINARY p_action = BINARY 'reject' AND voided_value IS NULL), 0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt decision invalid';
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,IF(BINARY p_action=BINARY 'approve','payment.void_approved','payment.void_rejected'),
                            CONVERT(UNHEX('__PAYMENT_TYPE__') USING utf8mb4),CAST(p_id AS CHAR),
                            IF(BINARY p_action=BINARY 'approve',
                                JSON_OBJECT('receipt_number',receipt_number_value,'decided_at',CAST(p_stamp AS CHAR),'reason',request_reason_value,'notes',p_notes),
                                JSON_OBJECT('receipt_number',receipt_number_value,'decided_at',CAST(p_stamp AS CHAR),'notes',p_notes)),
                            'gated',p_stamp,p_stamp,p_stamp);
                        SET audit_id=LAST_INSERT_ID();
                        IF BINARY p_action = BINARY 'approve' THEN
                            UPDATE payments SET void_decision_notes = p_notes, void_decided_by = p_actor,
                                void_decided_at = p_stamp, updated_at = p_updated WHERE id = p_id;
                        ELSE
                            UPDATE payments SET void_requested_at = NULL, void_requested_by = NULL, void_request_reason = NULL,
                                void_decision_notes = p_notes, void_decided_by = p_actor, void_decided_at = p_stamp,
                                updated_at = p_updated WHERE id = p_id;
                        END IF;
                    END IF;
                    IF ROW_COUNT() <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt transition not persisted';
                    END IF;
                    IF BINARY p_action=BINARY 'request' THEN
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.void_request_gated',CONVERT(UNHEX('__PAYMENT_TYPE__') USING utf8mb4),
                            CAST(p_id AS CHAR),JSON_OBJECT('reason',p_reason,'requested_at',CAST(p_stamp AS CHAR)),
                            'gated',p_stamp,p_stamp,p_stamp);
                        SET gated_audit_id=LAST_INSERT_ID();
                    ELSEIF BINARY p_action=BINARY 'void' THEN
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'payment.voided',CONVERT(UNHEX('__PAYMENT_TYPE__') USING utf8mb4),
                            CAST(p_id AS CHAR),JSON_OBJECT('receipt_number',receipt_number_value,'amount',minor_value/100.00,
                                'invoice_id',invoice_value,'meter_id',meter_value,'cash_session_id',session_id_value),
                            JSON_OBJECT('voided_at',DATE_FORMAT(p_stamp,'%Y-%m-%dT%H:%i:%s+00:00'),
                                'void_reason',p_reason,'voided_by',p_actor),p_via,p_stamp,p_stamp,p_stamp);
                        SET audit_id=LAST_INSERT_ID();
                    END IF;
                    RELEASE SAVEPOINT water_receipt_lifecycle;
                    SELECT audit_id, gated_audit_id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE financial_apply_receipt_lifecycle'.strtr($sql, [
            '__USER_TYPE__' => strtoupper(bin2hex(\App\Models\User::class)),
            '__PAYMENT_TYPE__' => strtoupper(bin2hex(Payment::class)), '__KEY__' => chr(96).'key'.chr(96),
        ]));
        $signature = str_replace('IN p_via VARCHAR(16)','IN p_via LONGTEXT',substr($sql, 0, strpos($sql, 'MODIFIES SQL DATA')));
        DB::unprepared('CREATE PROCEDURE '.self::NAME.$signature.str_replace('__PAYMENT_TYPE__',strtoupper(bin2hex(Payment::class)),<<<'SQL'
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE ticket VARCHAR(64);
                DECLARE payload LONGTEXT;
                DECLARE doc JSON;
                DECLARE source_doc JSON;
                DECLARE intent VARCHAR(36);
                DECLARE request_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE version_value BIGINT UNSIGNED;
                IF NOT COALESCE(BINARY p_action IN (BINARY 'request',BINARY 'reject',BINARY 'prove_intent'),0) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt monetary transition requires atomic void';
                END IF;
                SAVEPOINT water_receipt_decision;
                ROLLBACK TO SAVEPOINT water_receipt_decision;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_receipt_decision;
                        RELEASE SAVEPOINT water_receipt_decision;
                        RESIGNAL;
                    END;
                    SELECT fence_epoch INTO epoch_value FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                    SELECT version INTO version_value FROM financial_periods WHERE id=p_period FOR UPDATE;
                    IF BINARY p_action=BINARY 'prove_intent' THEN
                        IF NOT EXISTS (SELECT 1 FROM payments WHERE id=p_id AND voided_at IS NOT NULL FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Pending receipt intent requires atomic request';
                        END IF;
                        CALL financial_apply_receipt_lifecycle(p_period,p_id,p_action,p_actor,p_reason,p_notes,NULL,p_stamp,p_updated);
                    ELSE
                        IF NOT COALESCE(JSON_VALID(p_via) AND JSON_LENGTH(p_via)=2,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt decision independent permit required';
                        END IF;
                        SET ticket=JSON_UNQUOTE(JSON_EXTRACT(p_via,'$.permit'));
                        SET payload=JSON_UNQUOTE(JSON_EXTRACT(p_via,'$.payload'));
                        IF NOT COALESCE(REGEXP_LIKE(ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt decision independent permit required';
                        END IF;
                        SET doc=CAST(payload AS JSON);
                        SET intent=IF(JSON_TYPE(JSON_EXTRACT(doc,'$.intent_uuid'))='NULL',NULL,JSON_UNQUOTE(JSON_EXTRACT(doc,'$.intent_uuid')));
                        IF BINARY p_action=BINARY 'reject' THEN
                            SELECT id INTO request_id FROM audit_events WHERE event IN ('financial.void_request_gated','payment.void_requested','payment.void_rejected','payment.void_approved')
                                AND BINARY entity_id=BINARY CAST(p_id AS CHAR) AND HEX(entity_type)='__PAYMENT_TYPE__'
                                ORDER BY id DESC LIMIT 1 FOR UPDATE;
                        END IF;
                        SELECT JSON_OBJECT('subscriber_id',subscriber_id,'amount_minor',CAST(amount*100 AS SIGNED),
                            'source_uuid',sync_uuid,'requester_id',void_requested_by,'requested_at',CAST(void_requested_at AS CHAR),
                            'request_reason',void_request_reason,'decided_at',CAST(void_decided_at AS CHAR),
                            'voided_at',CAST(voided_at AS CHAR)) INTO source_doc FROM payments WHERE id=p_id AND deleted_at IS NULL FOR UPDATE;
                        IF NOT COALESCE(JSON_LENGTH(doc)=14 AND JSON_CONTAINS(doc,JSON_OBJECT(
                            'operation',CONCAT('receipt_void_',p_action),'scope','water','currency','YER',
                            'actor_id',p_actor,'receipt_id',p_id,'effective_on',CAST(DATE(DATE_ADD(p_stamp,INTERVAL 3 HOUR)) AS CHAR),
                            'period_id',p_period,'period_version',version_value,'fence_epoch',epoch_value,
                            'reason',p_reason,'notes',p_notes,'request_id',request_id,'intent_uuid',intent,'document',source_doc))
                            AND (intent IS NULL OR (BINARY p_action=BINARY 'request' AND REGEXP_LIKE(intent,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c'))),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt decision permit mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(ticket,CONCAT('receipt_void_',p_action),p_actor,p_period,SHA2(payload,256));
                        CALL financial_apply_receipt_lifecycle(p_period,p_id,p_action,p_actor,p_reason,p_notes,NULL,p_stamp,p_updated);
                        IF intent IS NOT NULL THEN
                            CALL financial_apply_receipt_lifecycle(p_period,p_id,'prove_intent',p_actor,p_reason,intent,NULL,p_stamp,p_updated);
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_receipt_decision;
                END;
            END
            SQL));
        $this->installAtomicVoid();
    }

    private function installAtomicVoid(): void
    {
        $sql = <<<'SQL'
            CREATE PROCEDURE financial_void_receipt_atomic(
                IN p_period BIGINT UNSIGNED, IN p_id BIGINT UNSIGNED, IN p_actor BIGINT UNSIGNED,
                IN p_reason TEXT, IN p_notes TEXT, IN p_via VARCHAR(16), IN p_stamp DATETIME,
                IN p_uuid VARCHAR(36), IN p_request BIGINT UNSIGNED, IN p_permit CHAR(64), IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE subscriber_value BIGINT UNSIGNED;
                DECLARE meter_value BIGINT UNSIGNED;
                DECLARE original_meter BIGINT UNSIGNED;
                DECLARE original_entry BIGINT UNSIGNED;
                DECLARE ledger_value BIGINT UNSIGNED;
                DECLARE minor_value BIGINT;
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE version_value BIGINT UNSIGNED;
                DECLARE day_value DATE;
                DECLARE allocation_payload LONGTEXT;
                DECLARE prior_revision BIGINT UNSIGNED DEFAULT NULL;
                DECLARE allocation_revision BIGINT UNSIGNED DEFAULT NULL;
                DECLARE prior_hash CHAR(64) DEFAULT NULL;
                DECLARE invoice_value BIGINT UNSIGNED DEFAULT 0;
                DECLARE next_invoice BIGINT UNSIGNED;
                DECLARE ledger_bytes LONGTEXT;
                DECLARE registry_bytes LONGTEXT;
                DECLARE registry_stamp VARCHAR(32);
                DECLARE prior_audit BIGINT UNSIGNED;
                DECLARE void_document JSON;
                DECLARE source_uuid_value VARCHAR(36);
                SAVEPOINT water_void_atomic;
                ROLLBACK TO SAVEPOINT water_void_atomic;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_void_atomic;
                        RELEASE SAVEPOINT water_void_atomic;
                        RESIGNAL;
                    END;
                    SET day_value=DATE(DATE_ADD(p_stamp,INTERVAL 3 HOUR));
                    IF NOT COALESCE(REGEXP_LIKE(p_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                        AND BINARY p_via IN (BINARY 'gated',BINARY 'approval')
                        AND CHAR_LENGTH(TRIM(p_reason)) BETWEEN 10 AND 1000
                        AND (p_notes IS NULL OR CHAR_LENGTH(p_notes)<=1000)
                        AND ((p_via='gated' AND p_request IS NULL AND p_notes IS NULL)
                            OR (p_via='approval' AND p_request>0)),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Atomic receipt void request invalid';
                    END IF;
                    SELECT fence_epoch INTO epoch_value FROM financial_scopes WHERE scope_key='water' AND mode='ACTIVE'
                        AND active_freeze_uuid IS NULL AND currency='YER' AND timezone='Asia/Aden' AND calendar_version=1 FOR UPDATE;
                    SELECT version INTO version_value FROM financial_periods WHERE id=p_period AND scope_key='water' AND state='OPEN'
                        AND day_value>=start_on AND day_value<next_on FOR UPDATE;
                    IF epoch_value IS NULL OR version_value IS NULL
                        OR NOT EXISTS (SELECT 1 FROM payment_issuance_locks WHERE id=1 FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_uuid FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Atomic receipt void destination invalid';
                    END IF;
                    SELECT p.subscriber_id,p.meter_id,COALESCE(p.meter_id,p.retired_meter_id),p.amount*100,x.id,p.sync_uuid
                        INTO subscriber_value,meter_value,original_meter,minor_value,original_entry,source_uuid_value
                        FROM payments p JOIN transactions x ON x.reference_id=p.id AND HEX(x.reference_type)='__PAYMENT_TYPE__'
                        AND x.type='payment' AND x.deleted_at IS NULL AND x.amount=p.amount
                        AND x.subscriber_id=p.subscriber_id AND x.meter_id<=>p.meter_id AND x.retired_meter_id<=>p.retired_meter_id
                        WHERE p.id=p_id AND p.payment_method='cash' AND p.deleted_at IS NULL AND p.voided_at IS NULL FOR UPDATE;
                    IF subscriber_value IS NULL OR minor_value<=0 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Atomic receipt void source invalid';
                    END IF;
                    IF p_via='approval' AND NOT EXISTS (SELECT 1 FROM audit_events a
                        WHERE a.id=p_request AND a.event='financial.void_request_gated'
                            AND HEX(a.entity_type)='__PAYMENT_TYPE__' AND a.entity_id=CAST(p_id AS CHAR)
                            AND NOT EXISTS (SELECT 1 FROM audit_events n WHERE n.id>a.id AND n.entity_type=a.entity_type
                                AND n.entity_id=a.entity_id AND n.event IN ('financial.void_request_gated','payment.void_requested',
                                    'payment.void_rejected','payment.void_approved')) FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Atomic receipt void approval request mismatch';
                    END IF;
                    IF NOT COALESCE(REGEXP_LIKE(p_permit,'^[0-9a-f]{64}$','c')
                        AND BINARY LEFT(p_payload,CHAR_LENGTH(CONCAT('water.receipt-void.v1',CHAR(10))))=
                            BINARY CONCAT('water.receipt-void.v1',CHAR(10))
                        AND JSON_VALID(SUBSTRING(p_payload,CHAR_LENGTH(CONCAT('water.receipt-void.v1',CHAR(10)))+1)),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt void independent permit mismatch';
                    END IF;
                    SET void_document=CAST(SUBSTRING(p_payload,CHAR_LENGTH(CONCAT('water.receipt-void.v1',CHAR(10)))+1) AS JSON);
                    IF NOT COALESCE(JSON_LENGTH(void_document)=17 AND JSON_CONTAINS(void_document,JSON_OBJECT(
                        'operation','receipt_void','scope','water','currency','YER','actor_id',p_actor,
                        'receipt_id',p_id,'subscriber_id',subscriber_value,'amount_minor',minor_value,
                        'source_uuid',source_uuid_value,'operation_uuid',p_uuid,'effective_on',CAST(day_value AS CHAR),
                        'via',p_via,'reason',p_reason,'notes',p_notes,'request_id',p_request,
                        'period_id',p_period,'period_version',version_value,'fence_epoch',epoch_value)),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt void independent permit mismatch';
                    END IF;
                    CALL financial_consume_operation_permit(p_permit,'receipt_void',p_actor,p_period,SHA2(p_payload,256));
                    SELECT COALESCE(MAX(id),0) INTO prior_audit FROM audit_events;
                    CALL financial_apply_source_ledger('payment_reversal',p_id,CONCAT('عكس الحركة المالية رقم ',original_entry),p_stamp,p_period);
                    CALL financial_apply_receipt_lifecycle(p_period,p_id,'void',p_actor,p_reason,NULL,p_via,p_stamp,p_stamp);
                    IF p_via='approval' THEN
                        CALL financial_apply_receipt_lifecycle(p_period,p_id,'approve',p_actor,NULL,p_notes,NULL,p_stamp,p_stamp);
                    END IF;
                    CALL financial_derive_receipt_allocation(subscriber_value,allocation_payload);
                    SELECT id,allocation_hash INTO prior_revision,prior_hash FROM payment_allocation_revisions
                        WHERE subscriber_id=subscriber_value ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                    IF prior_hash IS NULL OR BINARY prior_hash<>BINARY SHA2(allocation_payload,256) THEN
                        CALL financial_persist_allocation_snapshot(subscriber_value,p_period,allocation_payload,p_stamp,TRUE);
                        SELECT id INTO allocation_revision FROM payment_allocation_revisions
                            WHERE subscriber_id=subscriber_value ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                    END IF;
                    invoice_loop: LOOP
                        SELECT MIN(id) INTO next_invoice FROM invoices WHERE subscriber_id=subscriber_value
                            AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') AND id>invoice_value;
                        IF next_invoice IS NULL THEN LEAVE invoice_loop; END IF;
                        SET invoice_value=next_invoice;
                        CALL financial_apply_invoice_projection(p_period,invoice_value,'allocation',NULL,NULL,day_value,p_stamp);
                        CALL financial_apply_invoice_projection(p_period,invoice_value,'status',NULL,NULL,day_value,p_stamp);
                    END LOOP;
                    CALL financial_refresh_subscriber_balance(subscriber_value,p_period);
                    IF meter_value IS NOT NULL THEN
                        CALL financial_refresh_meter_balance(meter_value,p_period);
                    END IF;
                    SELECT id INTO ledger_value FROM transactions WHERE reference_id=p_id AND HEX(reference_type)='__PAYMENT_TYPE__'
                        AND type='payment_reversal' AND deleted_at IS NULL FOR UPDATE;
                    SET ledger_bytes=CONCAT('{"format":1,"transaction_id":"',ledger_value,
                        '","subscriber_id":"',subscriber_value,'","original_meter_id":',
                        IF(original_meter IS NULL,'null',CONCAT('"',original_meter,'"')),
                        ',"posting_type":"payment_reversal","reference_type":',JSON_QUOTE(CONVERT(UNHEX('__PAYMENT_TYPE__') USING utf8mb4)),
                        ',"reference_id":"',p_id,'","amount_minor":"',-minor_value,'","currency":"YER"}');
                    SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',p_uuid,
                        '","scope":"water","period_id":',p_period,',"effective_on":"',day_value,
                        '","epoch":',epoch_value,',"version":',version_value,
                        ',"legs":[{"source_type":"ledger_transaction","source_id":"',ledger_value,
                        '","leg":"subscriber","amount_minor":"',-minor_value,'","currency":"YER","source_hash":"',
                        SHA2(ledger_bytes,256),'"}]}');
                    SET registry_stamp=DATE_FORMAT(p_stamp,'%Y-%m-%dT%H:%i:%s.000000Z');
                    CALL financial_record_operation(p_uuid,'water',p_period,day_value,epoch_value,version_value,
                        registry_stamp,SHA2(registry_bytes,256),registry_bytes);
                    RELEASE SAVEPOINT water_void_atomic;
                    SELECT p_id AS atomic_void_id,allocation_revision AS allocation_revision,prior_audit AS prior_audit;
                END;
            END
            SQL;
        DB::unprepared(str_replace('__PAYMENT_TYPE__', strtoupper(bin2hex(Payment::class)), $sql));
    }

    public function atomicVoid(Payment $payment, int $actor, string $reason, ?string $notes,
        string $via, string $uuid, ?int $requestId, ?string $permit): Payment
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $stamp = now()->utc()->format('Y-m-d H:i:s');
        if ($permit === null || ! preg_match('/\A[0-9a-f]{64}\z/', $permit)) {
            throw new \DomainException('receipt_void_independent_permit_required');
        }
        $document = app(ReceiptVoidPermitIssuer::class)->locked(\App\Models\User::findOrFail($actor),
            (int) $payment->id, $uuid, $reason, $notes, $requestId);
        $payload = ReceiptVoidPermitIssuer::payload($document);
        $stmt = DB::connection()->getPdo()->prepare('CALL financial_void_receipt_atomic(?,?,?,?,?,?,?,?,?,?,?)');
        $result = null;
        try {
            $stmt->execute([$context['period_id'], $payment->id, $actor, $reason, $notes,
                $via, $stamp, $uuid, $requestId, $permit, $payload]);
            do {
                if ($stmt->columnCount() > 0) {
                    foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                        if (array_key_exists('atomic_void_id', $row)) $result = $row;
                    }
                }
            } while ($stmt->nextRowset());
        } catch (\PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1644 && in_array($error->errorInfo[2] ?? '', [
                'Receipt void independent permit mismatch','Financial permit missing, expired, used or mismatched',
            ], true)) throw new \DomainException('receipt_void_independent_permit_rejected', 0, $error);
            throw $error;
        } finally {
            $stmt->closeCursor();
        }
        if ((int) ($result['atomic_void_id'] ?? 0) !== (int) $payment->id) {
            throw new \DomainException('atomic_void_result_missing');
        }
        $actual = Payment::query()->lockForUpdate()->findOrFail($payment->id);
        if (! $actual->isVoided() || (int) $actual->voided_by !== $actor
            || $actual->void_reason !== $reason || $actual->voided_via !== $via
            || ($via === 'approval' && ((int) $actual->void_decided_by !== $actor || $actual->void_decision_notes !== $notes))) {
            throw new \DomainException('atomic_void_result_mismatch');
        }
        if ((int) ($result['allocation_revision'] ?? 0) > 0) {
            FinancialWriteGate::recordAllocationRevision((int) $result['allocation_revision']);
        }
        $audits = \App\Models\AuditEvent::query()->where('id', '>', (int) $result['prior_audit'])
            ->where('entity_type', Payment::class)->where('entity_id', (string) $payment->id)
            ->whereIn('event', ['payment.voided', 'payment.void_approved'])->orderBy('id')->lockForUpdate()->get();
        if ($audits->count() !== ($via === 'approval' ? 2 : 1)) {
            throw new \DomainException('atomic_void_audit_mismatch');
        }
        foreach ($audits as $audit) FinancialWriteGate::recordReceiptVoidAudit($audit);
        $operation = DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite($context, $uuid, $operation->payload_hash, 1);
        return $actual;
    }

    public function proveIntent(Payment $payment, int $actor, string $reason, string $uuid): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $stamp = now()->utc()->format('Y-m-d H:i:s');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $payment->id, 'prove_intent', $actor,
                $reason, $uuid, null, $stamp, $stamp]);
            $proof = $statement->fetch(\PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if ((int) ($proof['audit_id'] ?? 0) <= 0) throw new \DomainException('receipt_intent_audit_missing');
        FinancialWriteGate::recordReceiptVoidAudit(\App\Models\AuditEvent::query()->findOrFail($proof['audit_id']));
    }

    public static function decisionPayload(Payment $payment,int $actor,string $action,?string $reason,?string $notes,
        ?int $requestId,?string $intentUuid): string
    {
        $context=FinancialWriteGate::currentContext();
        return CashRefundPermitIssuer::payload(['operation'=>'receipt_void_'.$action,'scope'=>'water','currency'=>'YER',
            'actor_id'=>$actor,'receipt_id'=>(int)$payment->id,'effective_on'=>$context['effective_on'],
            'period_id'=>$context['period_id'],'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
            'reason'=>$reason,'notes'=>$notes,'request_id'=>$requestId,'intent_uuid'=>$intentUuid,
            'document'=>['subscriber_id'=>(int)$payment->subscriber_id,'amount_minor'=>\App\Support\AccountMoney::stored($payment),
                'source_uuid'=>$payment->sync_uuid,'requester_id'=>$payment->getRawOriginal('void_requested_by')===null?null:(int)$payment->getRawOriginal('void_requested_by'),
                'requested_at'=>$payment->getRawOriginal('void_requested_at'),'request_reason'=>$payment->getRawOriginal('void_request_reason'),
                'decided_at'=>$payment->getRawOriginal('void_decided_at'),'voided_at'=>$payment->getRawOriginal('voided_at')]]);
    }

    public function transition(Payment $payment, GatedReceiptVoidWriter $writer): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        if (! $writer->allowsMutation($payment)) throw new \DomainException('receipt_transition_context_invalid');
        $context = FinancialWriteGate::currentContext();
        $attributes = $payment->getAttributes();
        if ($payment->isDirty('voided_at') && $payment->voided_at !== null) {
            [$action, $actor, $reason, $notes, $via, $stamp] = ['void', $payment->voided_by,
                $payment->void_reason, null, $payment->voided_via, $attributes['voided_at']];
        } elseif ($payment->isDirty('void_requested_at') && $payment->void_requested_at !== null) {
            [$action, $actor, $reason, $notes, $via, $stamp] = ['request', $payment->void_requested_by,
                $payment->void_request_reason, null, null, $attributes['void_requested_at']];
        } elseif ($payment->isDirty('void_decided_at') && $payment->void_decided_at !== null) {
            [$action, $actor, $reason, $notes, $via, $stamp] = [$payment->isVoided() ? 'approve' : 'reject',
                $payment->void_decided_by, null, $payment->void_decision_notes, null, $attributes['void_decided_at']];
        } else {
            throw new \DomainException('receipt_transition_invalid');
        }
        [$permit,$payload]=$writer->decisionAuthority();
        if (!is_string($permit) || !preg_match('/\A[0-9a-f]{64}\z/',$permit) || !is_string($payload)) {
            throw new \DomainException('receipt_decision_independent_permit_required');
        }
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ids=[];
        try {
            $statement->execute([$context['period_id'], $payment->id, $action, $actor, $reason, $notes,
                json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR), $stamp, $payment->freshTimestampString()]);
            do {
                if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $proof) {
                    if ((int)($proof['audit_id']??0)>0) $ids[]=$proof['audit_id'];
                    if ((int)($proof['gated_audit_id']??0)>0) $ids[]=$proof['gated_audit_id'];
                }
            } while ($statement->nextRowset());
        } catch (\PDOException $error) {
            throw new \DomainException('receipt_decision_permit_rejected',0,$error);
        } finally {
            $statement->closeCursor();
        }
        $document=json_decode($payload,true,512,JSON_THROW_ON_ERROR);
        if (count($ids)!==($action==='request'?($document['intent_uuid']===null?2:3):1)) {
            throw new \DomainException('receipt_transition_audit_missing');
        }
        foreach ($ids as $id) {
            if ((int) $id <= 0) throw new \DomainException('receipt_transition_audit_missing');
            FinancialWriteGate::recordReceiptVoidAudit(\App\Models\AuditEvent::query()->findOrFail($id));
        }
        $actual = Payment::query()->findOrFail($payment->id);
        foreach ($payment->getDirty() as $key => $value) {
            if ($key !== 'updated_at' && ($actual->getAttributes()[$key] ?? null) !== $value) {
                // PDO may represent integral IDs as strings; normalize only
                // numeric identity fields, not reason/timestamp bytes.
                if (! in_array($key, ['voided_by', 'void_requested_by', 'void_decided_by'], true)
                    || (int) ($actual->getAttributes()[$key] ?? 0) !== (int) ($value ?? 0)) {
                    throw new \DomainException('receipt_transition_result_mismatch');
                }
            }
        }
        $payment->setRawAttributes($actual->getAttributes(), true);
    }
}
