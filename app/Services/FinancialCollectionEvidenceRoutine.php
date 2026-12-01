<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Fixed source-document writes; the gate independently binds the audit and,
 * for financial approvals, the newly recorded receipt and registry operation. */
final class FinancialCollectionEvidenceRoutine
{
    public const NAME = 'financial_record_collection_evidence';

    public static function enabled(): bool
    {
        return FinancialCashControlRoutine::enabled();
    }

    public function install(): void
    {
        if (! app()->environment(['testing','staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Collection evidence routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_day DATE, IN p_family VARCHAR(8), IN p_action VARCHAR(12),
             IN p_actor BIGINT UNSIGNED, IN p_id BIGINT UNSIGNED, IN p_uuid VARCHAR(36),
             IN p_subscriber BIGINT UNSIGNED, IN p_invoice BIGINT UNSIGNED, IN p_session BIGINT UNSIGNED,
             IN p_meter BIGINT UNSIGNED, IN p_minor BIGINT, IN p_method VARCHAR(24), IN p_source_day DATE,
             IN p_reference VARCHAR(255), IN p_reason TEXT, IN p_notes TEXT, IN p_payment BIGINT UNSIGNED,
             IN p_settlement VARCHAR(32), IN p_evidence_reference VARCHAR(150), IN p_bank_reference VARCHAR(150),
             IN p_evidence TEXT, IN p_recorded DATETIME, IN p_updated DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE v_scope VARCHAR(64) DEFAULT NULL;
                DECLARE v_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_recorded_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_lock BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_owner BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_subscriber BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_invoice BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_session BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_minor BIGINT DEFAULT NULL;
                DECLARE v_method VARCHAR(24) DEFAULT NULL;
                DECLARE v_uuid VARCHAR(36) DEFAULT NULL;
                DECLARE v_reference VARCHAR(255) DEFAULT NULL;
                DECLARE v_source_day DATE DEFAULT NULL;
                DECLARE v_created DATETIME DEFAULT NULL;
                DECLARE v_admin BOOLEAN DEFAULT FALSE;
                DECLARE v_submit BOOLEAN DEFAULT FALSE;
                DECLARE v_cash_approve BOOLEAN DEFAULT FALSE;
                DECLARE v_void_approve BOOLEAN DEFAULT FALSE;
                DECLARE v_capacity DECIMAL(65,0) DEFAULT NULL;
                DECLARE v_used DECIMAL(65,0) DEFAULT NULL;
                DECLARE v_result BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_before JSON DEFAULT NULL;
                DECLARE v_approval BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_transaction BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_hash CHAR(64) DEFAULT NULL;
                DECLARE v_payload JSON DEFAULT NULL;
                DECLARE v_approved_count BIGINT DEFAULT 0;
                DECLARE v_proven_count BIGINT DEFAULT 0;
                SAVEPOINT water_collection_evidence;
                ROLLBACK TO SAVEPOINT water_collection_evidence;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_collection_evidence;
                        RELEASE SAVEPOINT water_collection_evidence;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor > 0 AND p_updated >= p_recorded
                        AND BINARY p_family IN (BINARY 'claim', BINARY 'late')
                        AND BINARY p_action IN (BINARY 'submit',BINARY 'reject',BINARY 'approve',BINARY 'prove'),0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection evidence request invalid';
                    END IF;
                    SELECT scope_key INTO v_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO v_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month,'-01') AND next_on = DATE_ADD(start_on,INTERVAL 1 MONTH)
                        AND p_day >= start_on AND p_day < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures WHERE period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands WHERE period_id = p_period AND action = 'approve' FOR UPDATE)
                        FOR UPDATE;
                    SELECT id INTO v_recorded_period FROM financial_periods p WHERE p.scope_key = 'water'
                        AND p.state = 'OPEN' AND DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR)) >= p.start_on
                        AND DATE(DATE_ADD(p_updated,INTERVAL 3 HOUR)) < p.next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p.id FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands c WHERE c.period_id = p.id AND c.action = 'approve' FOR UPDATE)
                        FOR UPDATE;
                    SELECT id INTO v_lock FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF v_scope IS NULL OR v_period IS NULL OR v_recorded_period IS NULL OR v_lock IS NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection evidence period invalid';
                    END IF;
                    SET v_admin = EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                        WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                        AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web');
                    SET v_submit = EXISTS (SELECT 1 FROM permissions p WHERE BINARY p.guard_name = BINARY 'web'
                        AND (BINARY p.name = BINARY 'Create:Payment' OR (BINARY p_family = BINARY 'late' AND BINARY p.name = BINARY 'create_payment'))
                        AND (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id = p.id AND m.model_id = p_actor
                            AND HEX(m.model_type) = '__USER_TYPE__')
                        OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                            WHERE rp.permission_id = p.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')));
                    SET v_cash_approve = EXISTS (SELECT 1 FROM permissions p WHERE BINARY p.name = BINARY 'cash_sessions.approve'
                        AND BINARY p.guard_name = BINARY 'web' AND (EXISTS (SELECT 1 FROM model_has_permissions m
                            WHERE m.permission_id = p.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')
                        OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                            WHERE rp.permission_id = p.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')));
                    SET v_void_approve = EXISTS (SELECT 1 FROM permissions p WHERE BINARY p.name = BINARY 'payments.void.approve'
                        AND BINARY p.guard_name = BINARY 'web' AND (EXISTS (SELECT 1 FROM model_has_permissions m
                            WHERE m.permission_id = p.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')
                        OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                            WHERE rp.permission_id = p.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')));
                    IF BINARY p_action = BINARY 'prove' THEN
                        IF BINARY p_family <> BINARY 'late' OR p_id IS NULL OR NOT (v_admin OR (v_cash_approve AND v_void_approve))
                            OR p_uuid IS NOT NULL OR p_subscriber IS NOT NULL OR p_invoice IS NOT NULL
                            OR p_session IS NOT NULL OR p_meter IS NOT NULL OR p_minor IS NOT NULL
                            OR p_method IS NOT NULL OR p_source_day IS NOT NULL OR p_reference IS NOT NULL
                            OR p_reason IS NOT NULL OR p_notes IS NOT NULL OR p_payment IS NOT NULL
                            OR p_settlement IS NOT NULL OR p_evidence_reference IS NOT NULL OR p_bank_reference IS NOT NULL
                            OR p_evidence IS NOT NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Counted proof request invalid';
                        END IF;
                        SELECT r.cash_session_id,r.amount*100,s.variance_amount*100,a.id,t.id,e.source_hash,
                            JSON_OBJECT('operation_uuid',r.sync_uuid,'session_id',r.cash_session_id,
                                'approval_audit_id',a.id,'payment_id',r.payment_id,'transaction_id',t.id,
                                'ledger_hash',e.source_hash,'amount_minor',CAST(r.amount*100 AS SIGNED),
                                'effective_on',CAST(r.payment_date AS CHAR),'reference',r.evidence_reference,
                                'evidence',r.evidence,'new_cash_movement',JSON_EXTRACT('false','$'))
                            INTO v_session,v_minor,v_capacity,v_approval,v_transaction,v_hash,v_payload
                            FROM late_receipt_reviews r JOIN cash_sessions s ON s.id=r.cash_session_id
                            JOIN audit_events a ON a.entity_id=CAST(s.id AS CHAR) AND a.event='cash_session.approved'
                                AND HEX(a.entity_type)='__SESSION_TYPE__' AND a.actor_user_id=s.approved_by
                            JOIN payments p ON p.id=r.payment_id AND p.sync_uuid=r.sync_uuid AND p.subscriber_id=r.subscriber_id
                                AND p.amount=r.amount AND p.payment_method='cash' AND p.cash_session_id IS NULL
                                AND p.user_id=r.collector_id AND p.payment_date=r.payment_date
                                AND p.voided_at IS NULL AND p.deleted_at IS NULL
                            JOIN transactions t ON t.reference_id=p.id AND HEX(t.reference_type)='__PAYMENT_TYPE__'
                                AND t.type='payment' AND t.amount=r.amount AND t.subscriber_id=r.subscriber_id AND t.deleted_at IS NULL
                            JOIN financial_posting_operations o ON o.operation_uuid=r.sync_uuid AND o.scope_key='water'
                                AND o.period_id=p_period AND o.effective_on=p_day
                            JOIN financial_posting_events e ON e.operation_uuid=o.operation_uuid AND e.scope_key='water'
                                AND e.source_type='ledger_transaction' AND e.source_id=CAST(t.id AS CHAR)
                                AND e.leg='subscriber' AND e.currency='YER' AND e.amount_minor=r.amount*100
                            WHERE r.id=p_id AND r.status='approved' AND r.settlement_method='already_counted'
                                AND r.decided_by=p_actor AND r.collector_id=s.user_id AND r.collector_id<>p_actor
                                AND r.payment_date=p_day AND r.decided_at<=p_recorded
                                AND s.state='approved' AND s.settlement_basis='physical_cash'
                                AND s.variance_amount=s.counted_amount-s.expected_amount AND s.variance_amount>=0
                                AND EXISTS (SELECT 1 FROM audit_events d WHERE d.event='late_receipt.approved'
                                    AND d.entity_type='late_receipt_review' AND d.entity_id=CAST(r.id AS CHAR)
                                    AND d.actor_user_id=p_actor)
                                AND NOT EXISTS (SELECT 1 FROM treasury_late_cash_receipts c WHERE c.late_receipt_review_id=r.id)
                                AND NOT EXISTS (SELECT 1 FROM financial_posting_events x WHERE x.operation_uuid=o.operation_uuid
                                    AND x.id<>e.id) FOR UPDATE;
                        SELECT COALESCE(SUM(amount*100),0),COUNT(*) INTO v_used,v_approved_count
                            FROM late_receipt_reviews WHERE cash_session_id=v_session AND status='approved'
                                AND settlement_method='already_counted' AND id<>p_id FOR UPDATE;
                        SELECT COUNT(*) INTO v_proven_count FROM late_receipt_reviews r JOIN audit_events a
                            ON a.event='financial.counted_cash_allocated' AND a.entity_type='late_receipt_review'
                                AND a.entity_id=CAST(r.id AS CHAR) AND a.actor_user_id=r.decided_by
                            WHERE r.cash_session_id=v_session AND r.status='approved'
                                AND r.settlement_method='already_counted' AND r.id<>p_id FOR UPDATE;
                        IF v_payload IS NULL OR v_minor<=0 OR v_used<0 OR v_used+v_minor>v_capacity
                            OR v_approved_count<>v_proven_count THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Counted proof source invalid';
                        END IF;
                        SET v_payload=JSON_SET(v_payload,'$.capacity_minor',CAST(v_capacity AS SIGNED),
                            '$.allocated_before_minor',CAST(v_used AS SIGNED),'$.allocated_after_minor',CAST(v_used+v_minor AS SIGNED));
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.counted_cash_allocated','late_receipt_review',CAST(p_id AS CHAR),
                            v_payload,'internal',p_updated,p_recorded,p_updated);
                        SET v_result=p_id;
                    ELSEIF BINARY p_action = BINARY 'submit' THEN
                        IF p_id IS NOT NULL OR p_payment IS NOT NULL OR p_settlement IS NOT NULL OR p_evidence_reference IS NOT NULL
                            OR p_bank_reference IS NOT NULL OR p_evidence IS NOT NULL OR p_period <> v_recorded_period
                            OR NOT COALESCE(REGEXP_LIKE(p_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$','c')
                                AND p_minor BETWEEN 1 AND 999999999999 AND p_source_day <= DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR)),0)
                            OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id = p_subscriber FOR UPDATE)
                            OR (p_invoice IS NOT NULL AND NOT EXISTS (SELECT 1 FROM invoices
                                WHERE id = p_invoice AND subscriber_id = p_subscriber AND deleted_at IS NULL
                                AND (BINARY p_family = BINARY 'late' OR status NOT IN ('draft','cancelled')) FOR UPDATE))
                            OR EXISTS (SELECT 1 FROM payments WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM noncash_collection_claims WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection evidence source invalid';
                        END IF;
                        IF BINARY p_family = BINARY 'claim' THEN
                            IF NOT (v_admin OR v_submit) OR p_session IS NOT NULL OR p_meter IS NOT NULL OR p_reason IS NOT NULL
                                OR NOT COALESCE(BINARY p_method IN (BINARY 'bank_transfer',BINARY 'check')
                                    AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150,0)
                                OR EXISTS (SELECT 1 FROM noncash_collection_claims WHERE BINARY payment_method = BINARY p_method
                                    AND BINARY instrument_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM payments WHERE BINARY payment_method = BINARY p_method
                                    AND BINARY UPPER(TRIM(reference_number)) = BINARY p_reference FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Noncash claim source invalid';
                            END IF;
                            INSERT INTO noncash_collection_claims (sync_uuid,subscriber_id,invoice_id,submitted_by,amount_minor,
                                payment_method,instrument_reference,instrument_on,notes,status,created_at,updated_at)
                                VALUES (p_uuid,p_subscriber,p_invoice,p_actor,p_minor,p_method,p_reference,p_source_day,p_notes,'pending',p_recorded,p_updated);
                        ELSE
                            IF NOT (v_admin OR v_submit OR EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY r.name IN (BINARY 'admin',BINARY 'collector'))
                                OR (NOT EXISTS (SELECT 1 FROM model_has_roles m WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')
                                    AND EXISTS (SELECT 1 FROM users WHERE id = p_actor AND role IN ('super_admin','admin','collector'))))
                                OR NOT COALESCE(BINARY p_method IN (BINARY 'cash',BINARY 'bank_transfer',BINARY 'check'),0)
                                OR NOT EXISTS (SELECT 1 FROM cash_sessions WHERE id = p_session AND user_id = p_actor
                                    AND state <> 'open' AND closed_at IS NOT NULL AND p_source_day >= session_date
                                    AND p_source_day <= DATE(DATE_ADD(closed_at,INTERVAL 3 HOUR)) FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Late receipt source invalid';
                            END IF;
                            INSERT INTO late_receipt_reviews (sync_uuid,cash_session_id,collector_id,subscriber_id,invoice_id,
                                submitted_meter_id,amount,payment_date,payment_method,reference_number,reason,notes,status,created_at,updated_at)
                                VALUES (p_uuid,p_session,p_actor,p_subscriber,p_invoice,p_meter,p_minor / 100,p_source_day,
                                p_method,p_reference,p_reason,p_notes,'pending',p_recorded,p_updated);
                        END IF;
                        SET v_result = LAST_INSERT_ID();
                        IF BINARY p_family = BINARY 'claim' THEN
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'noncash_claim.submitted','noncash_collection_claim',CAST(v_result AS CHAR),
                                JSON_OBJECT('sync_uuid',p_uuid,'subscriber_id',p_subscriber,'invoice_id',p_invoice,
                                    'submitted_by',p_actor,'amount_minor',p_minor,'payment_method',p_method,
                                    'instrument_reference',p_reference,'instrument_on',CAST(p_source_day AS CHAR),'notes',p_notes),
                                'internal',p_updated,p_recorded,p_updated);
                        ELSE
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'late_receipt.submitted','late_receipt_review',CAST(v_result AS CHAR),
                                JSON_OBJECT('sync_uuid',p_uuid,'cash_session_id',p_session,'collector_id',p_actor,
                                    'subscriber_id',p_subscriber,'invoice_id',p_invoice,'submitted_meter_id',p_meter,
                                    'amount',CAST(CAST(p_minor / 100 AS DECIMAL(12,2)) AS CHAR),
                                    'payment_date',CAST(p_source_day AS CHAR),'payment_method',p_method,
                                    'reference_number',p_reference,'reason',p_reason,'notes',p_notes),
                                'internal',p_updated,p_recorded,p_updated);
                        END IF;
                    ELSE
                        IF p_uuid IS NOT NULL OR p_subscriber IS NOT NULL OR p_invoice IS NOT NULL OR p_session IS NOT NULL
                            OR p_meter IS NOT NULL OR p_minor IS NOT NULL OR p_method IS NOT NULL OR p_source_day IS NOT NULL
                            OR p_reference IS NOT NULL OR p_reason IS NOT NULL OR p_notes IS NOT NULL
                            OR NOT COALESCE(p_id > 0 AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 10 AND 2000,0)
                            OR NOT (v_admin OR (BINARY p_family = BINARY 'late' AND v_cash_approve AND v_void_approve)) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection decision authority invalid';
                        END IF;
                        IF BINARY p_family = BINARY 'claim' THEN
                            SELECT submitted_by,subscriber_id,invoice_id,amount_minor,payment_method,sync_uuid,
                                instrument_reference,instrument_on,created_at
                                INTO v_owner,v_subscriber,v_invoice,v_minor,v_method,v_uuid,v_reference,v_source_day,v_created
                                FROM noncash_collection_claims WHERE id = p_id AND status = 'pending'
                                AND payment_id IS NULL AND decided_by IS NULL AND decided_at IS NULL FOR UPDATE;
                        ELSE
                            SELECT collector_id,subscriber_id,invoice_id,amount * 100,payment_method,sync_uuid,
                                reference_number,payment_date,created_at,cash_session_id
                                INTO v_owner,v_subscriber,v_invoice,v_minor,v_method,v_uuid,v_reference,v_source_day,v_created,v_session
                                FROM late_receipt_reviews WHERE id = p_id AND status = 'pending'
                                AND payment_id IS NULL AND decided_by IS NULL AND decided_at IS NULL FOR UPDATE;
                            SELECT JSON_OBJECT('id',id,'sync_uuid',sync_uuid,'cash_session_id',cash_session_id,
                                'collector_id',collector_id,'subscriber_id',subscriber_id,'invoice_id',invoice_id,
                                'submitted_meter_id',submitted_meter_id,'amount',CAST(amount AS CHAR),
                                'payment_date',CAST(payment_date AS CHAR),'payment_method',payment_method,
                                'reference_number',reference_number,'reason',reason,'notes',notes,'status',status,
                                'payment_id',payment_id,'decided_by',decided_by,'decided_at',CAST(decided_at AS CHAR),
                                'settlement_method',settlement_method,'evidence_reference',evidence_reference,
                                'bank_clearance_reference',bank_clearance_reference,'evidence',evidence,
                                'created_at',CAST(created_at AS CHAR),'updated_at',CAST(updated_at AS CHAR))
                                INTO v_before FROM late_receipt_reviews WHERE id=p_id FOR UPDATE;
                        END IF;
                        IF v_owner IS NULL OR v_owner = p_actor OR p_recorded < v_created THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection decision source invalid';
                        END IF;
                        IF BINARY p_action = BINARY 'reject' THEN
                            IF p_payment IS NOT NULL OR p_settlement IS NOT NULL OR p_evidence_reference IS NOT NULL
                                OR p_bank_reference IS NOT NULL OR p_period <> v_recorded_period THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection rejection invalid';
                            END IF;
                            IF BINARY p_family = BINARY 'claim' THEN
                                UPDATE noncash_collection_claims SET status='rejected',decided_by=p_actor,
                                    decision_evidence=p_evidence,decided_at=p_recorded,updated_at=p_updated WHERE id=p_id;
                            ELSE
                                UPDATE late_receipt_reviews SET status='rejected',decided_by=p_actor,
                                    evidence=p_evidence,decided_at=p_recorded,updated_at=p_updated WHERE id=p_id;
                            END IF;
                        ELSE
                            IF NOT EXISTS (SELECT 1 FROM payments WHERE id=p_payment AND deleted_at IS NULL
                                AND subscriber_id=v_subscriber AND user_id=v_owner AND amount * 100 = v_minor
                                AND BINARY sync_uuid = BINARY v_uuid AND BINARY payment_method = BINARY v_method
                                AND invoice_id <=> v_invoice AND BINARY reference_number <=> BINARY v_reference
                                AND payment_date >= v_source_day FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection approval receipt invalid';
                            END IF;
                            -- Approval must match the authorization bound by receipt issuance,
                            -- including the independent actor and the exact evidence.
                            IF NOT EXISTS (SELECT 1 FROM financial_operation_permits t
                                JOIN financial_scopes s ON s.scope_key='water'
                                JOIN financial_periods p ON p.id=t.period_id AND p.scope_key=s.scope_key
                                WHERE t.operation_type='collection_settlement' AND t.settlement_receipt_id=p_payment
                                AND t.actor_id=p_actor AND t.period_id=p_period
                                AND t.fence_epoch=s.fence_epoch AND t.period_version=p.version
                                AND BINARY t.settlement_evidence_hash=BINARY SHA2(p_evidence,256)
                                AND ((p_family='claim' AND t.settlement_kind='claim' AND t.consumed_at IS NULL)
                                    OR (p_family='late' AND p_settlement='verified_non_cash'
                                        AND t.settlement_kind='late_bank' AND t.consumed_at IS NULL
                                        AND BINARY t.settlement_reference=BINARY p_evidence_reference
                                        AND BINARY t.settlement_bank_reference=BINARY p_bank_reference)
                                    OR (p_family='late' AND p_settlement='separate_handover'
                                        AND t.settlement_kind='late_cash' AND t.consumed_at IS NULL
                                        AND BINARY t.settlement_reference=BINARY p_evidence_reference)
                                    OR (p_family='late' AND p_settlement='already_counted'
                                        AND t.settlement_kind='already_counted' AND t.consumed_at IS NOT NULL
                                        AND BINARY t.settlement_reference=BINARY p_evidence_reference))
                                AND (t.expires_at>=UTC_TIMESTAMP(6) OR (t.settlement_kind='already_counted'
                                    AND t.consumed_at<=t.expires_at)) FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection approval independent permit mismatch';
                            END IF;
                            IF BINARY p_family = BINARY 'claim' THEN
                                IF p_settlement IS NOT NULL OR p_evidence_reference IS NOT NULL OR p_bank_reference IS NOT NULL
                                    OR NOT EXISTS (SELECT 1 FROM payments WHERE id=p_payment AND payment_date=p_day
                                        AND cash_session_id IS NULL FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Noncash approval invalid';
                                END IF;
                                UPDATE noncash_collection_claims SET status='cleared',payment_id=p_payment,decided_by=p_actor,
                                    decision_evidence=p_evidence,decided_at=p_recorded,updated_at=p_updated WHERE id=p_id;
                            ELSE
                                IF NOT COALESCE(CHAR_LENGTH(TRIM(p_evidence_reference)) BETWEEN 3 AND 150,0)
                                    OR NOT EXISTS (SELECT 1 FROM cash_sessions WHERE id=v_session AND user_id=v_owner AND state='approved' FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY evidence_reference = BINARY p_evidence_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference = BINARY p_evidence_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference = BINARY p_evidence_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM cash_handovers WHERE BINARY reference = BINARY p_evidence_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference = BINARY p_evidence_reference FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Late receipt approval evidence invalid';
                                END IF;
                                IF BINARY v_method = BINARY 'cash' THEN
                                    IF NOT COALESCE(BINARY p_settlement IN (BINARY 'already_counted',BINARY 'separate_handover'),0)
                                        OR p_bank_reference IS NOT NULL
                                        OR NOT EXISTS (SELECT 1 FROM payments WHERE id=p_payment AND payment_date=v_source_day FOR UPDATE) THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Late cash approval invalid';
                                    END IF;
                                    IF BINARY p_settlement = BINARY 'already_counted' THEN
                                        SELECT variance_amount*100 INTO v_capacity FROM cash_sessions WHERE id=v_session
                                            AND settlement_basis='physical_cash' AND variance_amount = counted_amount - expected_amount FOR UPDATE;
                                        SELECT COALESCE(SUM(amount*100),0) INTO v_used FROM late_receipt_reviews
                                            WHERE cash_session_id=v_session AND status='approved' AND settlement_method='already_counted' FOR UPDATE;
                                        IF NOT COALESCE(v_capacity-v_used >= v_minor,0) THEN
                                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Counted cash capacity invalid';
                                        END IF;
                                    END IF;
                                ELSEIF NOT COALESCE(BINARY v_method IN (BINARY 'bank_transfer',BINARY 'check')
                                    AND BINARY p_settlement = BINARY 'verified_non_cash'
                                    AND CHAR_LENGTH(TRIM(p_bank_reference)) BETWEEN 3 AND 150,0)
                                    OR NOT EXISTS (SELECT 1 FROM payments WHERE id=p_payment AND payment_date=p_day AND cash_session_id IS NULL FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Late bank approval invalid';
                                END IF;
                                UPDATE late_receipt_reviews SET status='approved',payment_id=p_payment,decided_by=p_actor,
                                    decided_at=p_recorded,settlement_method=p_settlement,evidence_reference=p_evidence_reference,
                                    bank_clearance_reference=p_bank_reference,evidence=p_evidence,updated_at=p_updated WHERE id=p_id;
                            END IF;
                        END IF;
                        SET v_result=p_id;
                        IF BINARY p_family = BINARY 'claim' AND BINARY p_action = BINARY 'reject' THEN
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'noncash_claim.rejected','noncash_collection_claim',CAST(v_result AS CHAR),
                                JSON_OBJECT('status','rejected','decided_by',p_actor,'decision_evidence',p_evidence,
                                    'decided_at',CAST(p_recorded AS CHAR),'updated_at',CAST(p_updated AS CHAR)),
                                'internal',p_updated,p_recorded,p_updated);
                        ELSEIF BINARY p_family = BINARY 'late' AND (BINARY p_action = BINARY 'reject'
                            OR (BINARY p_action = BINARY 'approve' AND BINARY p_settlement IN (BINARY 'already_counted',BINARY 'separate_handover'))) THEN
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,IF(BINARY p_action = BINARY 'reject','late_receipt.rejected','late_receipt.approved'),
                                'late_receipt_review',CAST(v_result AS CHAR),v_before,
                                JSON_OBJECT('status',IF(BINARY p_action = BINARY 'reject','rejected','approved'),
                                    'payment_id',p_payment,'decided_by',p_actor,'decided_at',CAST(p_recorded AS CHAR),
                                    'settlement_method',p_settlement,'evidence_reference',p_evidence_reference,
                                    'bank_clearance_reference',p_bank_reference,'evidence',p_evidence,
                                    'updated_at',CAST(p_updated AS CHAR),'new_cash_movement',JSON_EXTRACT('false','$'),
                                    'counted_cash_allocation',JSON_EXTRACT(IF(BINARY p_settlement = BINARY 'already_counted','true','false'),'$')),
                                'internal',p_updated,p_recorded,p_updated);
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_collection_evidence;
                    SELECT v_result AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE financial_apply_collection_evidence'.strtr($sql, [
            '__USER_TYPE__'=>strtoupper(bin2hex(User::class)),
            '__SESSION_TYPE__'=>strtoupper(bin2hex(\App\Models\CashSession::class)),
            '__PAYMENT_TYPE__'=>strtoupper(bin2hex(\App\Models\Payment::class)),
        ]));
        // Only the document submission and rejection boundary is exposed.
        // A monetary approval or proof can run only through the atomic receipt.
        $signature = substr($sql, 0, strpos($sql, 'MODIFIES SQL DATA'));
        DB::unprepared('CREATE PROCEDURE '.self::NAME.$signature.<<<'SQL'
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE ticket VARCHAR(64);
                DECLARE payload LONGTEXT;
                DECLARE doc JSON;
                DECLARE source_uuid VARCHAR(36) DEFAULT NULL;
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE version_value BIGINT UNSIGNED;
                IF NOT COALESCE(BINARY p_action IN (BINARY 'submit',BINARY 'reject'),0) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Collection approval requires atomic receipt';
                END IF;
                SAVEPOINT water_collection_authority;
                ROLLBACK TO SAVEPOINT water_collection_authority;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_collection_authority;
                        RELEASE SAVEPOINT water_collection_authority;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Collection evidence independent permit required';
                    END IF;
                    SET ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                    SET payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                    IF NOT COALESCE(REGEXP_LIKE(ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(payload),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Collection evidence independent permit required';
                    END IF;
                    SET doc=CAST(payload AS JSON);
                    SET p_evidence=IF(JSON_TYPE(JSON_EXTRACT(doc,'$.evidence'))='NULL',NULL,JSON_UNQUOTE(JSON_EXTRACT(doc,'$.evidence')));
                    SELECT fence_epoch INTO epoch_value FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                    SELECT version INTO version_value FROM financial_periods WHERE id=p_period FOR UPDATE;
                    IF BINARY p_action=BINARY 'reject' THEN
                        IF BINARY p_family=BINARY 'claim' THEN
                            SELECT sync_uuid INTO source_uuid FROM noncash_collection_claims WHERE id=p_id AND status='pending' FOR UPDATE;
                        ELSE
                            SELECT sync_uuid INTO source_uuid FROM late_receipt_reviews WHERE id=p_id AND status='pending' FOR UPDATE;
                        END IF;
                    END IF;
                    IF NOT COALESCE(JSON_LENGTH(doc)=14 AND JSON_CONTAINS(doc,JSON_OBJECT(
                        'operation',CONCAT('collection_',p_family,'_',p_action),'scope','water','currency','YER',
                        'actor_id',p_actor,'target_id',p_id,'family',p_family,'action',p_action,
                        'effective_on',CAST(p_day AS CHAR),'period_id',p_period,'fence_epoch',epoch_value,
                        'period_version',version_value,'evidence',p_evidence,'source_uuid',source_uuid))
                        AND BINARY CAST(JSON_EXTRACT(doc,'$.arguments') AS CHAR)=BINARY CAST(JSON_ARRAY(
                            p_uuid,p_subscriber,p_invoice,p_session,p_meter,p_minor,p_method,CAST(p_source_day AS CHAR),
                            p_reference,p_reason,p_notes,p_payment,p_settlement,p_evidence_reference,p_bank_reference) AS CHAR)
                        AND (BINARY p_action=BINARY 'submit' OR source_uuid IS NOT NULL)
                        AND DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR))=p_day
                        AND DATE(DATE_ADD(p_updated,INTERVAL 3 HOUR))=p_day,0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Collection evidence permit mismatch';
                    END IF;
                    CALL financial_consume_operation_permit(ticket,CONCAT('collection_',p_family,'_',p_action),p_actor,p_period,SHA2(payload,256));
                    CALL financial_apply_collection_evidence(p_period,p_day,p_family,p_action,p_actor,p_id,p_uuid,
                        p_subscriber,p_invoice,p_session,p_meter,p_minor,p_method,p_source_day,p_reference,p_reason,
                        p_notes,p_payment,p_settlement,p_evidence_reference,p_bank_reference,p_evidence,p_recorded,p_updated);
                    RELEASE SAVEPOINT water_collection_authority;
                END;
            END
            SQL);
    }

    public static function authority(string $family,string $action,int $actor,?int $id,array $record,
        ?string $permit,?int $verifier): string
    {
        $context=FinancialWriteGate::currentContext();
        $late=$family==='late';
        $evidence=null;
        $sourceUuid=null;
        if ($action==='submit') {
            $minor=$late ? \App\Support\CashCustodyAmounts::input($record['amount'],'amount',\App\Support\DecimalDomain::D12,1) : (int)$record['amount_minor'];
            $args=[$record['sync_uuid'],(int)$record['subscriber_id'],$record['invoice_id'],$record['cash_session_id']??null,
                $record['submitted_meter_id']??null,$minor,$record['payment_method'],$record[$late?'payment_date':'instrument_on'],
                $record[$late?'reference_number':'instrument_reference'],$record['reason']??null,$record['notes'],null,null,null,null];
        } else {
            $table=$late?'late_receipt_reviews':'noncash_collection_claims';
            $sourceUuid=DB::table($table)->where('id',$id)->where('status','pending')->lockForUpdate()->sole()->sync_uuid;
            $args=array_fill(0,15,null);
            $evidence=$record[$late?'evidence':'decision_evidence'];
        }
        $operation='collection_'.$family.'_'.$action;
        $payload=CashRefundPermitIssuer::payload(['operation'=>$operation,'scope'=>'water','currency'=>'YER',
            'actor_id'=>$actor,'target_id'=>$id,'family'=>$family,'action'=>$action,'effective_on'=>$context['effective_on'],
            'period_id'=>$context['period_id'],'fence_epoch'=>$context['epoch'],'period_version'=>$context['version'],
            'evidence'=>$evidence,'source_uuid'=>$sourceUuid,'arguments'=>$args]);
        if ($verifier!==null) return app(RefundSourcePermitIssuer::class)->issueLocked($verifier,$actor,$context['period_id'],$payload,$operation);
        if (!is_string($permit) || !preg_match('/\A[0-9a-f]{64}\z/',$permit)) throw new \DomainException('collection_evidence_independent_permit_required');
        return json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR);
    }

    public function submit(string $family, array $record,string $authority): int
    {
        $late = $family === 'late';
        $minor = $late ? \App\Support\CashCustodyAmounts::input($record['amount'], 'amount', \App\Support\DecimalDomain::D12, 1) : (int) $record['amount_minor'];
        $id = $this->call($family,'submit',(int) $record[$late ? 'collector_id' : 'submitted_by'],
            uuid: $record['sync_uuid'], subscriber: $record['subscriber_id'], invoice: $record['invoice_id'],
            session: $record['cash_session_id'] ?? null, meter: $record['submitted_meter_id'] ?? null, minor: $minor,
            method: $record['payment_method'], sourceDay: $record[$late ? 'payment_date' : 'instrument_on'],
            reference: $record[$late ? 'reference_number' : 'instrument_reference'], reason: $record['reason'] ?? null,
            notes: $record['notes'], evidence:$authority, recorded: (string) $record['created_at'], updated: (string) $record['updated_at']);
        $this->verify($family,$id,$record);
        return $id;
    }

    public function proveCounted(int $id, int $actor): void
    {
        $now = now()->utc()->format('Y-m-d H:i:s');
        $this->call('late','prove',$actor,id: $id,recorded: $now,updated: $now);
    }

    public function decide(string $family, int $id, array $record,?string $authority=null): void
    {
        $this->call($family,$record['status'] === 'rejected' ? 'reject' : 'approve',(int) $record['decided_by'],
            id: $id, payment: $record['payment_id'] ?? null, settlement: $record['settlement_method'] ?? null,
            evidenceReference: $record['evidence_reference'] ?? null, bankReference: $record['bank_clearance_reference'] ?? null,
            evidence: $authority ?? $record[$family === 'late' ? 'evidence' : 'decision_evidence'],
            recorded: (string) $record['decided_at'], updated: (string) $record['updated_at']);
        $this->verify($family,$id,$record);
    }

    private function call(string $family,string $action,int $actor,?int $id=null,?string $uuid=null,?int $subscriber=null,
        ?int $invoice=null,?int $session=null,?int $meter=null,?int $minor=null,?string $method=null,?string $sourceDay=null,
        ?string $reference=null,?string $reason=null,?string $notes=null,?int $payment=null,?string $settlement=null,
        ?string $evidenceReference=null,?string $bankReference=null,?string $evidence=null,?string $recorded=null,?string $updated=null): int
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context=FinancialWriteGate::currentContext();
        $stmt=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',',array_fill(0,24,'?')).')');
        try {
            $stmt->execute([$context['period_id'],$context['effective_on'],$family,$action,$actor,$id,$uuid,$subscriber,$invoice,
                $session,$meter,$minor,$method,$sourceDay,$reference,$reason,$notes,$payment,$settlement,$evidenceReference,
                $bankReference,$evidence,$recorded,$updated]);
            $row=$stmt->fetch(\PDO::FETCH_ASSOC);
            if (! $row || (int) $row['id'] <= 0) throw new \DomainException('collection_evidence_result_missing');
            return (int) $row['id'];
        } catch (\PDOException $error) {
            if (in_array($action,['submit','reject'],true)) throw new \DomainException('collection_evidence_permit_rejected',0,$error);
            throw $error;
        } finally {
            $stmt->closeCursor();
        }
    }

    private function verify(string $family,int $id,array $record): void
    {
        $table=$family === 'late' ? 'late_receipt_reviews' : 'noncash_collection_claims';
        $row=DB::table($table)->where('id',$id)->lockForUpdate()->sole();
        foreach ($record as $key=>$value) {
            if ($value === null ? $row->$key !== null : (string) $row->$key !== (string) $value) {
                throw new \DomainException('collection_evidence_result_mismatch');
            }
        }
    }
}
