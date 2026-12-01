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
             IN p_notes TEXT, IN p_reason TEXT, IN p_uuid CHAR(36), IN p_recorded DATETIME,
             IN p_permit CHAR(64), IN p_payload LONGTEXT, IN p_decision_evidence TEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE receipt_id BIGINT UNSIGNED;
                DECLARE signed_statement LONGTEXT DEFAULT NULL;
                DECLARE signed_document JSON DEFAULT NULL;
                DECLARE source_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE allocation_payload LONGTEXT;
                DECLARE allocation_revision BIGINT UNSIGNED DEFAULT NULL;
                DECLARE ledger_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE invoice_value BIGINT UNSIGNED DEFAULT 0;
                DECLARE next_invoice BIGINT UNSIGNED DEFAULT NULL;
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE version_value BIGINT UNSIGNED;
                DECLARE ledger_bytes LONGTEXT;
                DECLARE registry_bytes LONGTEXT;
                DECLARE registry_stamp VARCHAR(32);
                DECLARE counted_actor BIGINT UNSIGNED DEFAULT NULL;
                DECLARE counted_reference VARCHAR(150) DEFAULT NULL;
                DECLARE settlement_kind VARCHAR(24);
                DECLARE destination_value BIGINT UNSIGNED;
                DECLARE treasury_value BIGINT UNSIGNED;
                DECLARE treasury_bytes LONGTEXT;
                DECLARE treasury_leg LONGTEXT;
                DECLARE bank_reference_value VARCHAR(150);
                DECLARE bank_source_bytes LONGTEXT;
                DECLARE bank_line_value BIGINT UNSIGNED;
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
                    -- Noncash receipts must already have independent authority.
                    -- Cash late reviews require a distinct signed operation for
                    -- either new cash movement or already-counted allocation.
                    IF BINARY p_mode=BINARY 'cash' THEN
                        IF NOT COALESCE(REGEXP_LIKE(p_permit,'^[0-9a-f]{64}$','c')
                            AND BINARY LEFT(p_payload,CHAR_LENGTH(CONCAT('water.cash-receipt.v1',CHAR(10))))
                                =BINARY CONCAT('water.cash-receipt.v1',CHAR(10)),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash receipt independent permit mismatch';
                        END IF;
                        SET signed_statement=SUBSTRING(p_payload,CHAR_LENGTH(CONCAT('water.cash-receipt.v1',CHAR(10)))+1);
                        IF NOT COALESCE(JSON_VALID(signed_statement),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash receipt independent permit mismatch';
                        END IF;
                        SET signed_document=CAST(signed_statement AS JSON);
                        IF NOT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.operation'))='cash_receipt'
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.scope'))='water'
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.currency'))='YER'
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.actor_id'))=CAST(p_payer AS CHAR)
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.subscriber_id'))=CAST(p_subscriber AS CHAR)
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.amount_minor'))=CAST(p_minor AS CHAR)
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.source_uuid'))=BINARY p_uuid
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.effective_on'))=CAST(p_date AS CHAR)
                            AND p_date=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR))
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.period_id'))=CAST(p_period AS CHAR)
                            AND JSON_CONTAINS(signed_document,JSON_OBJECT('cash_session_id',p_session,'invoice_id',p_invoice,
                                'meter_id',p_meter,'reference',p_reference,'reason',p_reason,'notes',p_notes))
                            AND EXISTS (SELECT 1 FROM financial_operation_permits t
                                JOIN financial_scopes s ON s.scope_key='water'
                                JOIN financial_periods p ON p.id=t.period_id AND p.scope_key=s.scope_key
                                WHERE t.ticket_hash=SHA2(p_permit,256) AND t.operation_type='cash_receipt'
                                AND t.actor_id=p_payer AND t.period_id=p_period
                                AND t.payload_hash=SHA2(p_payload,256) AND t.consumed_at IS NULL
                                AND t.settlement_receipt_id IS NULL AND t.expires_at>=UTC_TIMESTAMP(6)
                                AND t.fence_epoch=s.fence_epoch AND t.period_version=p.version
                                AND CAST(t.fence_epoch AS CHAR)=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.fence_epoch'))
                                AND CAST(t.period_version AS CHAR)=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.period_version')) FOR UPDATE),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash receipt independent permit mismatch';
                        END IF;
                    ELSEIF (BINARY p_mode = BINARY 'claim'
                        OR BINARY p_mode = BINARY 'late'
                        OR p_permit IS NOT NULL OR p_payload IS NOT NULL) THEN
                        IF NOT COALESCE(REGEXP_LIKE(p_permit,'^[0-9a-f]{64}$','c')
                            AND JSON_VALID(p_payload) AND JSON_LENGTH(p_payload)=4,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt settlement independent permit required';
                        END IF;
                        SET signed_statement=JSON_UNQUOTE(JSON_EXTRACT(p_payload,'$[0]'));
                        IF NOT COALESCE(BINARY LEFT(signed_statement,CHAR_LENGTH(CONCAT('water.collection-settlement.v1',CHAR(10))))
                            = BINARY CONCAT('water.collection-settlement.v1',CHAR(10)),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt settlement permit mismatch';
                        END IF;
                        SET signed_statement=SUBSTRING(signed_statement,CHAR_LENGTH(CONCAT('water.collection-settlement.v1',CHAR(10)))+1);
                        IF NOT COALESCE(JSON_VALID(signed_statement),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt settlement permit mismatch';
                        END IF;
                        SET signed_document=JSON_EXTRACT(signed_statement,'$.document');
                        IF BINARY p_mode = BINARY 'claim' THEN
                            SELECT id INTO source_value FROM noncash_collection_claims WHERE BINARY sync_uuid=BINARY p_uuid FOR UPDATE;
                        ELSE
                            SET source_value=p_review;
                        END IF;
                        IF NOT COALESCE(BINARY p_mode IN (BINARY 'claim', BINARY 'late')
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_statement,'$.scope'))='water'
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_statement,'$.currency'))='YER'
                            AND (JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.operation'))=IF(p_mode='claim','claim',IF(p_method='cash','late_cash','late_bank'))
                                OR (p_mode='late' AND p_method='cash'
                                    AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.operation'))='already_counted'
                                    AND EXISTS (SELECT 1 FROM late_receipt_reviews v JOIN cash_sessions c ON c.id=v.cash_session_id
                                        WHERE v.id=p_review AND c.state='approved' AND c.settlement_basis='physical_cash'
                                        AND CAST(c.id AS CHAR)=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.destination_id'))
                                        AND c.variance_amount=c.counted_amount-c.expected_amount
                                        AND c.variance_amount*100-COALESCE((SELECT SUM(r.amount*100) FROM late_receipt_reviews r
                                            WHERE r.cash_session_id=c.id AND r.status='approved' AND r.settlement_method='already_counted'),0)>=p_minor FOR UPDATE)))
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.source_id'))=CAST(source_value AS CHAR)
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.source_uuid'))=BINARY p_uuid
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.amount_minor'))=CAST(p_minor AS CHAR)
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.period_id'))=CAST(p_period AS CHAR)
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.effective_on'))=CAST(p_date AS CHAR)
                            AND EXISTS (SELECT 1 FROM financial_operation_permits t
                                JOIN financial_scopes s ON s.scope_key='water'
                                JOIN financial_periods p ON p.id=t.period_id AND p.scope_key=s.scope_key
                                WHERE t.ticket_hash=SHA2(p_permit,256) AND t.operation_type='collection_settlement'
                                AND t.period_id=p_period AND t.actor_id<>p_payer
                                AND CAST(t.actor_id AS CHAR)=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.actor_id'))
                                AND t.payload_hash=SHA2(p_payload,256) AND t.consumed_at IS NULL AND t.settlement_receipt_id IS NULL
                                AND t.expires_at>=UTC_TIMESTAMP(6) AND t.fence_epoch=s.fence_epoch
                                AND t.period_version=p.version FOR UPDATE),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt settlement permit mismatch';
                        END IF;
                    END IF;
                    INSERT INTO payments (subscriber_id, meter_id, invoice_id, user_id, cash_session_id, receipt_number,
                        amount, payment_date, payment_method, reference_number, notes, reason, sync_uuid, created_at, updated_at)
                    VALUES (p_subscriber, p_meter, p_invoice, p_payer, p_session, p_number,
                        p_minor / 100.00, p_date, p_method, p_reference, p_notes, p_reason, p_uuid, p_recorded, p_recorded);
                    SET receipt_id = LAST_INSERT_ID();
                    IF signed_document IS NOT NULL AND BINARY p_mode=BINARY 'cash' THEN
                        UPDATE financial_operation_permits
                            SET settlement_receipt_id=receipt_id, settlement_kind='cash_receipt'
                            WHERE ticket_hash=SHA2(p_permit,256) AND operation_type='cash_receipt'
                                AND payload_hash=SHA2(p_payload,256) AND consumed_at IS NULL AND settlement_receipt_id IS NULL;
                        IF ROW_COUNT()<>1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash receipt permit binding failed';
                        END IF;
                        CALL financial_consume_operation_permit(p_permit,'cash_receipt',p_payer,p_period,SHA2(p_payload,256));

                    ELSEIF signed_document IS NOT NULL THEN
                        UPDATE financial_operation_permits
                            SET settlement_receipt_id=receipt_id,
                                settlement_kind=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.operation')),
                                settlement_reference=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.reference')),
                                settlement_bank_reference=NULLIF(JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.bank_reference')),'null'),
                                settlement_evidence_hash=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.evidence_hash'))
                            WHERE ticket_hash=SHA2(p_permit,256) AND operation_type='collection_settlement'
                                AND payload_hash=SHA2(p_payload,256) AND consumed_at IS NULL AND settlement_receipt_id IS NULL;
                        IF ROW_COUNT()<>1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receipt settlement permit binding failed';
                        END IF;
                    END IF;
                    SET settlement_kind=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.operation'));
                    IF settlement_kind IN ('already_counted','late_cash','claim','late_bank') THEN
                        SET counted_actor=CAST(JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.actor_id')) AS UNSIGNED);
                        SET counted_reference=JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.reference'));
                        IF NOT COALESCE(CHAR_LENGTH(TRIM(p_decision_evidence)) BETWEEN 10 AND 2000
                            AND BINARY SHA2(p_decision_evidence,256)=BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.evidence_hash')),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Counted receipt decision evidence mismatch';
                        END IF;
                        IF settlement_kind='already_counted' THEN
                            CALL financial_consume_operation_permit(p_permit,'collection_settlement',
                                counted_actor,p_period,SHA2(p_payload,256));
                        END IF;
                    ELSEIF p_decision_evidence IS NOT NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected counted receipt evidence';
                    END IF;
                    IF BINARY p_mode=BINARY 'cash' OR counted_actor IS NOT NULL THEN
                        -- Complete the ordinary or counted cash receipt inside this same
                        -- savepoint. Nested routines have no commit authority.
                        CALL financial_derive_receipt_allocation(p_subscriber,allocation_payload);
                        CALL financial_persist_allocation_snapshot(p_subscriber,p_period,allocation_payload,p_recorded,TRUE);
                        SELECT id INTO allocation_revision FROM payment_allocation_revisions
                            WHERE subscriber_id=p_subscriber ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                        IF allocation_revision IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash receipt allocation missing';
                        END IF;
                        invoice_loop: LOOP
                            SELECT MIN(id) INTO next_invoice FROM invoices WHERE subscriber_id=p_subscriber
                                AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') AND id>invoice_value;
                            IF next_invoice IS NULL THEN LEAVE invoice_loop; END IF;
                            SET invoice_value=next_invoice;
                            CALL financial_apply_invoice_projection(p_period,invoice_value,'allocation',NULL,NULL,p_date,p_recorded);
                            CALL financial_apply_invoice_projection(p_period,invoice_value,'status',NULL,NULL,p_date,p_recorded);
                        END LOOP;
                        CALL financial_apply_source_ledger('payment',receipt_id,CONCAT('سند قبض رقم ',p_number),p_recorded,p_period);
                        SELECT id INTO ledger_value FROM transactions WHERE reference_id=receipt_id
                            AND HEX(reference_type)='__PAYMENT_TYPE__' AND type='payment' AND deleted_at IS NULL FOR UPDATE;
                        IF ledger_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash receipt ledger missing';
                        END IF;
                        IF p_meter IS NULL THEN
                            CALL financial_refresh_subscriber_balance(p_subscriber,p_period);
                        ELSE
                            CALL financial_refresh_meter_balance(p_meter,p_period);
                        END IF;
                        SELECT fence_epoch INTO epoch_value FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO version_value FROM financial_periods WHERE id=p_period FOR UPDATE;
                        SET ledger_bytes=CONCAT('{"format":1,"transaction_id":"',ledger_value,
                            '","subscriber_id":"',p_subscriber,'","original_meter_id":',
                            IF(p_meter IS NULL,'null',CONCAT('"',p_meter,'"')),
                            ',"posting_type":"payment","reference_type":',JSON_QUOTE(CONVERT(UNHEX('__PAYMENT_TYPE__') USING utf8mb4)),
                            ',"reference_id":"',receipt_id,'","amount_minor":"',p_minor,'","currency":"YER"}');
                        SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',p_uuid,
                            '","scope":"water","period_id":',p_period,',"effective_on":"',p_date,
                            '","epoch":',epoch_value,',"version":',version_value,
                            ',"legs":[{"source_type":"ledger_transaction","source_id":"',ledger_value,
                            '","leg":"subscriber","amount_minor":"',p_minor,'","currency":"YER","source_hash":"',
                            SHA2(ledger_bytes,256),'"}]}');
                        SET registry_stamp=DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z');
                        IF counted_actor IS NOT NULL THEN
                            SET bank_reference_value=IF(settlement_kind='late_bank',
                                JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.bank_reference')),NULL);
                            CALL financial_apply_collection_evidence(p_period,p_date,IF(settlement_kind='claim','claim','late'),
                                'approve',counted_actor,IF(settlement_kind='claim',source_value,p_review),
                                NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,receipt_id,
                                CASE settlement_kind WHEN 'claim' THEN NULL WHEN 'late_bank' THEN 'verified_non_cash'
                                    WHEN 'already_counted' THEN 'already_counted' ELSE 'separate_handover' END,
                                IF(settlement_kind='claim',NULL,counted_reference),bank_reference_value,p_decision_evidence,p_recorded,p_recorded);
                        END IF;
                        IF settlement_kind='late_cash' THEN
                            SET destination_value=CAST(JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.destination_id')) AS UNSIGNED);
                            CALL financial_append_collection_treasury('cash',p_period,p_review,destination_value,counted_actor,
                                counted_reference,p_decision_evidence,p_date,p_recorded,p_permit,p_payload);
                            SELECT x.id,CONCAT('{"format":1,"posting_id":"',x.id,
                                '","kind":"late_cash_receipt","account_id":"',x.treasury_account_id,
                                '","amount_minor":"',p_minor,'","effective_on":"',x.effective_on,
                                '","reference":',JSON_QUOTE(x.evidence_reference),
                                ',"actor_id":"',x.posted_by,'","payment_id":"',receipt_id,
                                '","subscriber_id":"',p_subscriber,'","ledger_hash":"',SHA2(ledger_bytes,256),
                                '","source":{"receipt_id":"',d.id,'","review_id":"',r.id,
                                '","session_id":"',r.cash_session_id,'","collector_id":"',r.collector_id,
                                '","sync_uuid":',JSON_QUOTE(r.sync_uuid),',"payment_date":',JSON_QUOTE(CAST(r.payment_date AS CHAR)),
                                ',"settlement_method":',JSON_QUOTE(r.settlement_method),',"evidence":',JSON_QUOTE(d.evidence),
                                '},"currency":"YER"}')
                                INTO treasury_value,treasury_bytes
                                FROM treasury_late_cash_receipts d JOIN treasury_postings x ON x.treasury_late_cash_receipt_id=d.id
                                JOIN late_receipt_reviews r ON r.id=d.late_receipt_review_id
                                WHERE d.late_receipt_review_id=p_review FOR UPDATE;
                            IF treasury_value IS NULL OR treasury_bytes IS NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Atomic late cash treasury missing';
                            END IF;
                        ELSEIF settlement_kind IN ('claim','late_bank') THEN
                            SET bank_line_value=CAST(JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.line_id')) AS UNSIGNED);
                            CALL financial_append_collection_treasury('bank',p_period,receipt_id,bank_line_value,counted_actor,
                                COALESCE(bank_reference_value,counted_reference),p_decision_evidence,p_date,p_recorded,p_permit,p_payload);
                            SELECT x.id,CONCAT('{"format":1,"posting_id":"',x.id,
                                '","kind":"bank_collection","account_id":"',x.treasury_account_id,
                                '","amount_minor":"',p_minor,'","effective_on":"',x.effective_on,
                                '","reference":',JSON_QUOTE(x.evidence_reference),
                                ',"actor_id":"',x.posted_by,'","payment_id":"',receipt_id,
                                '","subscriber_id":"',p_subscriber,'","ledger_hash":"',SHA2(ledger_bytes,256),
                                '","source":{"collection_id":"',d.id,'","statement_id":"',s.id,
                                '","statement_hash":',JSON_QUOTE(s.content_hash),',"line_id":"',l.id,
                                '","bank_reference":',JSON_QUOTE(l.bank_reference),',"match_id":"',m.id,
                                '","imported_by":"',s.imported_by,'","matched_by":"',m.matched_by,
                                '","payment_method":',JSON_QUOTE(d.payment_method),',"payment_reference":',JSON_QUOTE(d.payment_reference),
                                ',"receipt_number":',JSON_QUOTE(d.receipt_number),',"evidence":',JSON_QUOTE(d.evidence))
                                INTO treasury_value,bank_source_bytes
                                FROM treasury_bank_collections d JOIN treasury_postings x ON x.treasury_bank_collection_id=d.id
                                JOIN bank_statement_lines l ON l.id=d.bank_statement_line_id
                                JOIN bank_statements s ON s.id=l.bank_statement_id
                                JOIN bank_statement_matches m ON m.bank_statement_line_id=l.id AND m.treasury_posting_id=x.id
                                WHERE d.payment_id=receipt_id FOR UPDATE;
                            IF settlement_kind='claim' THEN
                                SELECT CONCAT(',"claim":{"id":"',q.id,'","sync_uuid":',JSON_QUOTE(q.sync_uuid),
                                    ',"submitted_by":"',q.submitted_by,'","decided_by":"',q.decided_by,
                                    '","instrument_on":',JSON_QUOTE(CAST(q.instrument_on AS CHAR)),
                                    ',"instrument_reference":',JSON_QUOTE(q.instrument_reference),
                                    ',"decided_at":',JSON_QUOTE(CAST(q.decided_at AS CHAR)),
                                    ',"evidence":',JSON_QUOTE(q.decision_evidence),'}')
                                    INTO treasury_bytes FROM noncash_collection_claims q WHERE q.id=source_value FOR UPDATE;
                            ELSE
                                SELECT CONCAT(',"late_review":{"id":"',r.id,'","sync_uuid":',JSON_QUOTE(r.sync_uuid),
                                    ',"session_id":"',r.cash_session_id,'","collector_id":"',r.collector_id,
                                    '","decided_by":"',r.decided_by,'","decided_at":',JSON_QUOTE(CAST(r.decided_at AS CHAR)),
                                    ',"payment_date":',JSON_QUOTE(CAST(r.payment_date AS CHAR)),
                                    ',"evidence_reference":',JSON_QUOTE(r.evidence_reference),
                                    ',"bank_clearance_reference":',JSON_QUOTE(r.bank_clearance_reference),
                                    ',"evidence":',JSON_QUOTE(r.evidence),'}')
                                    INTO treasury_bytes FROM late_receipt_reviews r WHERE r.id=p_review FOR UPDATE;
                            END IF;
                            SET treasury_bytes=CONCAT(bank_source_bytes,treasury_bytes,'},"currency":"YER"}');
                        END IF;
                        IF settlement_kind IN ('late_cash','claim','late_bank') THEN
                            IF treasury_value IS NULL OR treasury_bytes IS NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Atomic receipt treasury proof missing';
                            END IF;
                            SET treasury_leg=CONCAT('{"source_type":"treasury_posting","source_id":"',treasury_value,
                                '","leg":"treasury","amount_minor":"',p_minor,'","currency":"YER","source_hash":"',
                                SHA2(treasury_bytes,256),'"}');
                            SET registry_bytes=CONCAT(LEFT(registry_bytes,CHAR_LENGTH(registry_bytes)-2),',',treasury_leg,']}');
                        END IF;
                        CALL financial_record_operation(p_uuid,'water',p_period,p_date,epoch_value,version_value,
                            registry_stamp,SHA2(registry_bytes,256),registry_bytes);

                        IF settlement_kind='already_counted' THEN
                            CALL financial_apply_collection_evidence(p_period,p_date,'late','prove',counted_actor,p_review,
                                NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,p_recorded,p_recorded);
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_receipt_document;
                    SELECT receipt_id AS receipt_id, allocation_revision AS allocation_revision;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, ['__USER_TYPE__' => strtoupper(bin2hex(\App\Models\User::class)), '__PAYMENT_TYPE__' => strtoupper(bin2hex(Payment::class))]));
    }

    public function issue(Payment $payment, PaymentService $service, string $mode, ?int $review, int $minor, ?array $authorization = null): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if (! $service->allowsReceiptCreation($payment) || $payment->payment_date->toDateString() !== $context['effective_on']) {
            throw new \DomainException('receipt_document_context_invalid');
        }
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',', array_fill(0, 20, '?')).')');
        try {
            $statement->execute([$context['period_id'], $mode, $review, $payment->subscriber_id,
                $payment->meter_id, $payment->invoice_id, $payment->user_id, $payment->cash_session_id,
                $payment->receipt_number, $minor, $payment->payment_date->toDateString(), $payment->payment_method,
                $payment->reference_number, $payment->notes, $payment->reason, $payment->sync_uuid,
                now()->utc()->format('Y-m-d H:i:s'), $authorization['permit'] ?? null, $authorization['payload'] ?? null, $authorization['decision_evidence'] ?? null]);
            $id = 0;
            $revisionId = 0;
            // The nested allocation and ledger routines return their own
            // informational rowsets. Only the final named result is authority.
            do {
                if ($statement->columnCount() > 0) {
                    foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                        if (array_key_exists('receipt_id', $row)) {
                            $id = (int) $row['receipt_id'];
                            $revisionId = (int) ($row['allocation_revision'] ?? 0);
                        }
                    }
                }
            } while ($statement->nextRowset());
        } catch (\PDOException $error) {
            if ($mode === 'cash' && (int) ($error->errorInfo[1] ?? 0) === 1644
                && in_array($error->errorInfo[2] ?? '', ['Cash receipt independent permit mismatch',
                    'Cash receipt permit binding failed', 'Financial permit missing, expired, used or mismatched'], true)) {
                throw new \DomainException('cash_receipt_independent_permit_rejected', 0, $error);
            }
            throw $error;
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
        if ($mode === 'cash' || ($authorization['decision_evidence'] ?? null) !== null) {
            $revision = DB::table('payment_allocation_revisions')->where('id', $revisionId)->lockForUpdate()->sole();
            if ((int) $revision->subscriber_id !== (int) $actual->subscriber_id
                || ! app(AllocationSnapshotIntegrity::class)->valid($revision)) {
                throw new \DomainException('cash_receipt_atomic_allocation_mismatch');
            }
            FinancialWriteGate::recordAllocationRevision($revisionId);
            $operation = DB::table('financial_posting_operations')->where('operation_uuid', $actual->sync_uuid)->lockForUpdate()->sole();
            FinancialWriteGate::recordRegistryWrite($context, $actual->sync_uuid, $operation->payload_hash,
                DB::table('financial_posting_events')->where('operation_uuid', $actual->sync_uuid)->count());
        }
        // Keep the exact privately authorized instance: the ledger writer
        // checks that instance after creation. No model save bypass for callers.
        $payment->setRawAttributes($actual->getAttributes(), true);
        $payment->exists = true;
        $payment->wasRecentlyCreated = true;
    }
}
