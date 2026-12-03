<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashSession;
use App\Models\User;
use App\Support\CashCustodyAmounts as Cash;
use Illuminate\Support\Facades\DB;

/** Fixed cash-session transitions, with a funded opening and its treasury
 * debit in the same SQL savepoint. The parent gate still checks authenticated
 * actor, held-cash reservation, audit and complete registry effects. */
final class FinancialCashSessionRoutine
{
    public const NAME = 'financial_transition_cash_session';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Cash session routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_action VARCHAR(16), IN p_id BIGINT UNSIGNED,
             IN p_actor BIGINT UNSIGNED, IN p_collector BIGINT UNSIGNED, IN p_square BIGINT UNSIGNED,
             IN p_minor BIGINT, IN p_account BIGINT UNSIGNED, IN p_reference VARCHAR(150),
             IN p_evidence TEXT, IN p_notes TEXT, IN p_day DATE, IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuance_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE session_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE owner_value BIGINT UNSIGNED;
                DECLARE origin_value DATE;
                DECLARE state_value VARCHAR(20);
                DECLARE opening_value DECIMAL(14,2);
                DECLARE expected_value DECIMAL(65,0);
                DECLARE funding_value BIGINT UNSIGNED;
                DECLARE funding_posting BIGINT UNSIGNED;
                DECLARE permit_ticket VARCHAR(64);
                DECLARE permit_payload LONGTEXT;
                DECLARE permit_doc JSON;
                DECLARE funding_uuid VARCHAR(36);
                DECLARE opening_hash VARCHAR(64);
                DECLARE scope_epoch BIGINT UNSIGNED;
                DECLARE period_version BIGINT UNSIGNED;
                DECLARE source_bytes LONGTEXT;
                DECLARE registry_bytes LONGTEXT;
                DECLARE admin_value BOOLEAN DEFAULT FALSE;
                DECLARE supervisor_value BOOLEAN DEFAULT FALSE;
                DECLARE opener_value BOOLEAN DEFAULT FALSE;
                DECLARE balance_value DECIMAL(65,0);
                DECLARE before_payload JSON DEFAULT NULL;
                DECLARE after_payload JSON DEFAULT NULL;
                DECLARE snapshot_payload JSON;
                DECLARE method_payload JSON;
                DECLARE cash_total DECIMAL(65,2);
                DECLARE collection_total DECIMAL(65,2);
                DECLARE receipt_total BIGINT;
                DECLARE void_total BIGINT;
                SAVEPOINT water_cash_session;
                ROLLBACK TO SAVEPOINT water_cash_session;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_cash_session;
                        RELEASE SAVEPOINT water_cash_session;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor > 0 AND p_recorded IS NOT NULL AND p_day = DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND BINARY p_action IN (BINARY 'open', BINARY 'fund', BINARY 'close', BINARY 'approve', BINARY 'reject'),0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session request invalid';
                    END IF;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO period_value FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND p_day >= start_on AND p_day < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuance_value FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF scope_value IS NULL OR period_value IS NULL OR issuance_value IS NULL
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session authority invalid';
                    END IF;
                    SET admin_value = EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                        WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                        AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web');
                    SET supervisor_value = admin_value OR EXISTS (SELECT 1 FROM permissions q
                        WHERE BINARY q.guard_name = BINARY 'web' AND q.name IN ('cash_sessions.approve','Approve:CashSession')
                        AND __PERMISSION__);
                    SET opener_value = admin_value OR EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                        WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                        AND BINARY r.name = BINARY 'collector' AND BINARY r.guard_name = BINARY 'web')
                        OR EXISTS (SELECT 1 FROM permissions q WHERE BINARY q.guard_name = BINARY 'web'
                            AND q.name IN ('cash_sessions.manage','Create:Payment','create_payment') AND __PERMISSION__);
                    IF BINARY p_action=BINARY 'fund' THEN
                        IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Collector funding independent permit required';
                        END IF;
                        SET permit_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                        SET permit_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                        IF NOT COALESCE(REGEXP_LIKE(permit_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(permit_payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Collector funding independent permit required';
                        END IF;
                        SET permit_doc=CAST(permit_payload AS JSON);
                        SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(permit_doc,'$.record.evidence'));
                        SET funding_uuid=JSON_UNQUOTE(JSON_EXTRACT(permit_doc,'$.operation_uuid'));
                        SELECT fence_epoch INTO scope_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO period_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                        SELECT source_hash INTO opening_hash FROM financial_posting_events WHERE scope_key='water'
                            AND source_type='treasury_opening' AND leg='opening' AND BINARY source_id=BINARY CAST(p_account AS CHAR) FOR UPDATE;
                        IF NOT COALESCE(JSON_LENGTH(permit_doc)=13 AND opening_hash IS NOT NULL
                            AND REGEXP_LIKE(funding_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                            AND JSON_CONTAINS(permit_doc,JSON_OBJECT('operation','collector_funding','scope','water','currency','YER',
                                'actor_id',p_actor,'effective_on',CAST(p_day AS CHAR),'period_id',p_period,'period_version',period_version,
                                'fence_epoch',scope_epoch,'opening_hash',opening_hash,
                                'record',JSON_OBJECT('account_id',p_account,'collector_id',p_collector,'amount_minor',p_minor,
                                    'reference',p_reference,'evidence',p_evidence,'square_id',p_square,'notes',p_notes)))
                            AND BINARY CAST(JSON_EXTRACT(permit_doc,'$.source_watermark') AS CHAR)=BINARY CAST(__SOURCE_WATERMARK__ AS CHAR)
                            AND JSON_CONTAINS(JSON_EXTRACT(permit_doc,'$.liquidity'),JSON_OBJECT('account_id',p_account,
                                'channel','cash','amount_minor',p_minor,'effective_on',CAST(p_day AS CHAR)))
                            AND (JSON_EXTRACT(permit_doc,'$.liquidity.reserve_enforced')=JSON_EXTRACT('false','$')
                                OR CAST(JSON_UNQUOTE(JSON_EXTRACT(permit_doc,'$.liquidity.margin_minor')) AS SIGNED)>=p_minor),0)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY funding_uuid FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Collector funding permit state invalid';
                        END IF;
                        CALL financial_consume_operation_permit(permit_ticket,'collector_funding',p_actor,p_period,SHA2(permit_payload,256));
                    END IF;
                    IF BINARY p_action IN (BINARY 'open', BINARY 'fund') THEN
                        IF p_id IS NOT NULL OR NOT COALESCE(p_collector > 0 AND p_minor BETWEEN 0 AND 99999999999999,0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_collector AND disabled_at IS NULL FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM cash_sessions WHERE user_id = p_collector AND state = 'open' FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session opening invalid';
                        END IF;
                        IF BINARY p_action = BINARY 'open' THEN
                            IF NOT opener_value OR p_actor <> p_collector OR p_minor <> 0
                                OR p_account IS NOT NULL OR p_reference IS NOT NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session opening authority invalid';
                            END IF;
                            SET after_payload=JSON_OBJECT('collector_id',p_collector,'square_id',p_square,'opening_minor',p_minor,'notes',p_notes);
                            IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session lifecycle independent permit required';
                            END IF;
                            SET permit_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET permit_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(REGEXP_LIKE(permit_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(permit_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session lifecycle independent permit required';
                            END IF;
                            SET permit_doc=CAST(permit_payload AS JSON);
                            SELECT fence_epoch INTO scope_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO period_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            IF NOT COALESCE(JSON_LENGTH(permit_doc)=11 AND JSON_CONTAINS(permit_doc,JSON_OBJECT(
                                'operation',CONCAT('cash_session_',p_action),'scope','water','currency','YER',
                                'actor_id',p_actor,'session_id',p_id,'effective_on',CAST(p_day AS CHAR),
                                'period_id',p_period,'period_version',period_version,'fence_epoch',scope_epoch,'document',after_payload))
                                AND BINARY CAST(JSON_EXTRACT(permit_doc,'$.source_watermark') AS CHAR)=BINARY CAST(__SOURCE_WATERMARK__ AS CHAR),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session lifecycle permit mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(permit_ticket,CONCAT('cash_session_',p_action),p_actor,p_period,SHA2(permit_payload,256));
                        ELSE
                            IF NOT admin_value OR p_actor = p_collector OR p_minor <= 0
                                OR NOT COALESCE(p_account > 0 AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150
                                    AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 10 AND 2000,0)
                                OR NOT EXISTS (SELECT 1 FROM treasury_accounts a JOIN financial_posting_events e
                                    ON e.source_type = 'treasury_opening' AND e.scope_key = 'water' AND e.leg = 'opening'
                                    AND BINARY e.source_id = BINARY CAST(a.id AS CHAR) AND e.amount_minor = a.opening_minor
                                    WHERE a.id = p_account AND a.channel = 'cash' AND a.opening_on <= p_day FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM cash_session_fundings WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM cash_handovers WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session funding invalid';
                            END IF;
                            SELECT a.opening_minor + COALESCE((SELECT SUM(t.amount_minor) FROM treasury_postings t
                                WHERE t.treasury_account_id = a.id),0) INTO balance_value FROM treasury_accounts a
                                WHERE a.id = p_account FOR UPDATE;
                            IF balance_value < p_minor THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session funding exceeds cash';
                            END IF;
                        END IF;
                        INSERT INTO cash_sessions (user_id, square_id, session_date, opening_amount, settlement_basis,
                            state, opened_at, opening_notes, created_at, updated_at)
                        VALUES (p_collector, p_square, p_day, p_minor / 100.00, 'physical_cash',
                            'open', p_recorded, p_notes, p_recorded, p_recorded);
                        SET session_value = LAST_INSERT_ID();
                        IF BINARY p_action = BINARY 'fund' THEN
                            INSERT INTO cash_session_fundings (cash_session_id, treasury_account_id, amount_minor, reference,
                                evidence, issued_by, issued_on, created_at, updated_at)
                            VALUES (session_value, p_account, p_minor, p_reference, p_evidence, p_actor, p_day, p_recorded, p_recorded);
                            SET funding_value = LAST_INSERT_ID();
                            INSERT INTO treasury_postings (treasury_account_id, cash_session_funding_id, kind, amount_minor,
                                effective_on, evidence_reference, posted_by, created_at, updated_at)
                            VALUES (p_account, funding_value, 'collector_funding', -p_minor, p_day, p_reference,
                                p_actor, p_recorded, p_recorded);
                            SET funding_posting=LAST_INSERT_ID();
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'treasury.collector_funded','cash_session_funding',CAST(funding_value AS CHAR),
                                JSON_OBJECT('cash_session_id',session_value,'treasury_account_id',p_account,'amount_minor',p_minor,
                                    'reference',p_reference,'evidence',p_evidence,'issued_by',p_actor,'issued_on',CAST(p_day AS CHAR),
                                    'posting_id',funding_posting,'subscriber_receipt_created',JSON_EXTRACT('false','$')),
                                'internal',p_recorded,p_recorded,p_recorded);
                        END IF;
                    ELSE
                        IF p_collector IS NOT NULL OR p_square IS NOT NULL OR p_account IS NOT NULL
                            OR p_reference IS NOT NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session transition invalid';
                        END IF;
                        SELECT id, user_id, session_date, state, opening_amount
                            INTO session_value, owner_value, origin_value, state_value, opening_value
                            FROM cash_sessions WHERE id = p_id FOR UPDATE;
                        IF session_value IS NULL OR origin_value > p_day
                            OR NOT EXISTS (SELECT 1 FROM financial_periods p WHERE p.scope_key = 'water'
                                AND p.state = 'OPEN' AND p.start_on = CONCAT(p.month, '-01') AND p.next_on = DATE_ADD(p.start_on, INTERVAL 1 MONTH)
                                AND origin_value >= p.start_on AND origin_value < p.next_on
                                AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p.id FOR UPDATE)
                                AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p.id AND j.action = 'approve' FOR UPDATE) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session source period invalid';
                        END IF;
                        __SNAPSHOT__
                        SET before_payload = snapshot_payload;
                        IF BINARY p_action = BINARY 'close' THEN
                            IF state_value <> 'open' OR (owner_value <> p_actor AND NOT supervisor_value)
                                OR NOT COALESCE(p_minor BETWEEN 0 AND 99999999999999,0)
                                OR EXISTS (SELECT 1 FROM payments WHERE cash_session_id = p_id AND payment_method = 'cash'
                                    AND deleted_at IS NULL AND voided_at IS NULL AND amount <= 0 FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session closure invalid';
                            END IF;
                            SELECT opening_value * 100 + COALESCE(SUM(amount * 100),0) INTO expected_value
                                FROM payments WHERE cash_session_id = p_id AND payment_method = 'cash'
                                AND deleted_at IS NULL AND voided_at IS NULL FOR UPDATE;
                            IF expected_value < 0 OR expected_value > 99999999999999 THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session expected amount invalid';
                            END IF;
                            SELECT JSON_OBJECT('collector_id',user_id,'session_date',CAST(session_date AS CHAR),
                                'opened_at',CAST(opened_at AS CHAR),'opening_minor',CAST(opening_amount*100 AS SIGNED),
                                'expected_minor',CAST(expected_value AS SIGNED),'counted_minor',p_minor,'notes',p_notes,'state',state)
                                INTO after_payload FROM cash_sessions WHERE id=p_id FOR UPDATE;
                            IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session lifecycle independent permit required';
                            END IF;
                            SET permit_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET permit_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(REGEXP_LIKE(permit_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(permit_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session lifecycle independent permit required';
                            END IF;
                            SET permit_doc=CAST(permit_payload AS JSON);
                            SELECT fence_epoch INTO scope_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO period_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            IF NOT COALESCE(JSON_LENGTH(permit_doc)=11 AND JSON_CONTAINS(permit_doc,JSON_OBJECT(
                                'operation',CONCAT('cash_session_',p_action),'scope','water','currency','YER',
                                'actor_id',p_actor,'session_id',p_id,'effective_on',CAST(p_day AS CHAR),
                                'period_id',p_period,'period_version',period_version,'fence_epoch',scope_epoch,'document',after_payload))
                                AND BINARY CAST(JSON_EXTRACT(permit_doc,'$.source_watermark') AS CHAR)=BINARY CAST(__SOURCE_WATERMARK__ AS CHAR),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session lifecycle permit mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(permit_ticket,CONCAT('cash_session_',p_action),p_actor,p_period,SHA2(permit_payload,256));
                            UPDATE cash_sessions SET settlement_basis = 'physical_cash', expected_amount = expected_value / 100.00,
                                counted_amount = p_minor / 100.00, variance_amount = (p_minor - expected_value) / 100.00,
                                state = 'closed', closed_at = p_recorded, closing_notes = p_notes, updated_at = p_recorded WHERE id = p_id;
                        ELSE
                            IF state_value <> 'closed' OR owner_value = p_actor OR NOT supervisor_value OR p_minor IS NOT NULL
                                OR CHAR_LENGTH(COALESCE(p_notes,'')) > 1000
                                OR (BINARY p_action = BINARY 'reject' AND CHAR_LENGTH(TRIM(COALESCE(p_notes,''))) < 10) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session decision invalid';
                            END IF;
                            IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session decision independent permit required';
                            END IF;
                            SET permit_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET permit_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(REGEXP_LIKE(permit_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(permit_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session decision independent permit required';
                            END IF;
                            SET permit_doc=CAST(permit_payload AS JSON);
                            SELECT fence_epoch INTO scope_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO period_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            SELECT JSON_OBJECT('collector_id',user_id,'session_date',CAST(session_date AS CHAR),
                                    'expected_minor',CAST(expected_amount*100 AS SIGNED),'counted_minor',CAST(counted_amount*100 AS SIGNED),
                                    'variance_minor',CAST(variance_amount*100 AS SIGNED),'closed_at',CAST(closed_at AS CHAR),
                                    'notes',p_notes,'state',state) INTO after_payload FROM cash_sessions WHERE id=p_id FOR UPDATE;
                            IF NOT COALESCE(JSON_LENGTH(permit_doc)=11 AND JSON_CONTAINS(permit_doc,JSON_OBJECT(
                                'operation','cash_session_decision','scope','water','currency','YER','actor_id',p_actor,
                                'session_id',p_id,'action',p_action,'effective_on',CAST(p_day AS CHAR),
                                'period_id',p_period,'period_version',period_version,'fence_epoch',scope_epoch,
                                'document',after_payload)),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash session decision permit mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(permit_ticket,'cash_session_decision',p_actor,p_period,SHA2(permit_payload,256));
                            UPDATE cash_sessions SET state = IF(BINARY p_action = BINARY 'approve','approved','rejected'),
                                approved_at = IF(BINARY p_action = BINARY 'approve',p_recorded,NULL),
                                approved_by = p_actor, approval_notes = p_notes, updated_at = p_recorded WHERE id = p_id;
                        END IF;
                    END IF;
                    __SNAPSHOT__
                    SET after_payload = snapshot_payload;
                    INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                    VALUES (p_actor,CASE p_action WHEN 'open' THEN 'cash_session.opened' WHEN 'fund' THEN 'cash_session.opened'
                        WHEN 'close' THEN 'cash_session.closed' WHEN 'approve' THEN 'cash_session.approved' ELSE 'cash_session.rejected' END,
                        CONVERT(UNHEX('__SESSION_TYPE__') USING utf8mb4),CAST(session_value AS CHAR),
                        before_payload,after_payload,'internal',p_recorded,p_recorded,p_recorded);
                    IF BINARY p_action=BINARY 'fund' THEN
                        SET source_bytes=CONCAT('{"format":1,"posting_id":"',funding_posting,'","kind":"collector_funding","funding_id":"',funding_value,
                            '","account_id":"',p_account,'","session_id":"',session_value,'","collector_id":"',p_collector,
                            '","issuer_id":"',p_actor,'","effective_on":"',p_day,'","amount_minor":"',-p_minor,
                            '","reference":',JSON_QUOTE(p_reference),',"evidence":',JSON_QUOTE(p_evidence),',"currency":"YER"}');
                        SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',funding_uuid,'","scope":"water","period_id":',p_period,
                            ',"effective_on":"',p_day,'","epoch":',scope_epoch,',"version":',period_version,
                            ',"legs":[{"source_type":"treasury_posting","source_id":"',funding_posting,
                            '","leg":"treasury","amount_minor":"',-p_minor,'","currency":"YER","source_hash":"',SHA2(source_bytes,256),'"}]}');
                        CALL financial_record_operation(funding_uuid,'water',p_period,p_day,scope_epoch,period_version,
                            DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(registry_bytes,256),registry_bytes);
                    END IF;
                    RELEASE SAVEPOINT water_cash_session;
                    SELECT session_value AS id;
                END;
            END
            SQL;
        // Only lifecycle transitions of unallocated, unhanded-over tills are supported.
        // Subsequent custody movements have their own independent audit documents.
        $snapshot = <<<'SQL'
            IF EXISTS (SELECT 1 FROM cash_handovers WHERE cash_session_id=session_value FOR UPDATE)
                OR EXISTS (SELECT 1 FROM closed_cash_corrections WHERE cash_session_id=session_value FOR UPDATE)
                OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE cash_session_id=session_value
                    AND status='approved' FOR UPDATE) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash session lifecycle snapshot already settled';
            END IF;
            SELECT COALESCE(SUM(IF(payment_method='cash',amount,0)),0),COALESCE(SUM(amount),0),COUNT(*)
                INTO cash_total,collection_total,receipt_total FROM payments WHERE cash_session_id=session_value
                AND deleted_at IS NULL AND (voided_at IS NULL OR voided_via='closed_correction') FOR UPDATE;
            SELECT COUNT(*) INTO void_total FROM payments WHERE cash_session_id=session_value AND deleted_at IS NULL
                AND voided_at IS NOT NULL AND (voided_via IS NULL OR voided_via<>'closed_correction') FOR UPDATE;
            SET method_payload=JSON_ARRAY();
            SELECT COALESCE((SELECT JSON_ARRAYAGG(JSON_OBJECT('payment_method',g.payment_method,'receipts',g.receipts,
                    'total',CAST(CAST(g.total AS DECIMAL(14,2)) AS CHAR))) OVER (ORDER BY g.payment_method
                    ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)
                FROM (SELECT payment_method,COUNT(*) AS receipts,SUM(amount) AS total FROM payments
                    WHERE cash_session_id=session_value AND deleted_at IS NULL
                    AND (voided_at IS NULL OR voided_via='closed_correction') GROUP BY payment_method) g LIMIT 1),JSON_ARRAY())
                INTO method_payload;
            SELECT JSON_OBJECT('id',c.id,'state',c.state,'session_date',CAST(c.session_date AS CHAR),
                'collector',u.name,'square',q.name,'opening_amount',CAST(c.opening_amount AS CHAR),
                'opening_funding',JSON_OBJECT('status',IF(f.id IS NULL,IF(c.opening_amount=0,'not_required','legacy_unverified'),
                    IF(c.opening_amount>0 AND f.amount_minor=c.opening_amount*100 AND f.issued_by<>c.user_id
                        AND f.issued_on=c.session_date AND t.kind='collector_funding' AND t.amount_minor=-f.amount_minor
                        AND t.treasury_account_id=f.treasury_account_id AND t.effective_on=f.issued_on
                        AND t.evidence_reference=f.reference,'documented','inconsistent')),
                    'reference',f.reference,'amount_minor',f.amount_minor),
                'settlement_basis',IF(c.state='open','physical_cash',COALESCE(c.settlement_basis,'legacy_recorded')),
                'expected_amount',CAST(CAST(IF(c.state='open',c.opening_amount+cash_total,c.expected_amount) AS DECIMAL(14,2)) AS CHAR),
                'cash_collections',CAST(CAST(cash_total AS DECIMAL(14,2)) AS CHAR),
                'non_cash_collections',CAST(CAST(collection_total-cash_total AS DECIMAL(14,2)) AS CHAR),
                'total_collections',CAST(CAST(collection_total AS DECIMAL(14,2)) AS CHAR),
                'counted_amount',CAST(c.counted_amount AS CHAR),'variance_amount',CAST(c.variance_amount AS CHAR),
                'counted_cash_allocation_eligible',JSON_EXTRACT(IF(c.state='approved','true','false'),'$'),
                'counted_cash_surplus_capacity',CAST(CAST(IF(c.state='approved',GREATEST(0,c.variance_amount),0) AS DECIMAL(14,2)) AS CHAR),
                'counted_cash_surplus_allocated','0.00',
                'counted_cash_surplus_available',CAST(CAST(IF(c.state='approved',GREATEST(0,c.variance_amount),0) AS DECIMAL(14,2)) AS CHAR),
                'treasury_handover',JSON_OBJECT('status',IF(c.state='approved',IF(c.counted_amount=0,'not_required','pending'),'not_eligible'),
                    'basis','approved_counted_cash_custody','target_amount',IF(c.state='approved',CAST(c.counted_amount AS CHAR),NULL),
                    'received_amount','0.00','remaining_amount',IF(c.state='approved',CAST(c.counted_amount AS CHAR),NULL)),
                'receipts',receipt_total,'voided_receipts',void_total,'post_close_corrections',JSON_ARRAY(),
                'post_close_correction_total','0.00','by_method',method_payload,
                'opened_at',DATE_FORMAT(c.opened_at,'%Y-%m-%dT%H:%i:%s+00:00'),
                'closed_at',DATE_FORMAT(c.closed_at,'%Y-%m-%dT%H:%i:%s+00:00'),
                'approved_at',DATE_FORMAT(c.approved_at,'%Y-%m-%dT%H:%i:%s+00:00'),
                'approved_by',a.name,'notes',c.opening_notes,'closing_notes',c.closing_notes,'approval_notes',c.approval_notes)
                INTO snapshot_payload FROM cash_sessions c JOIN users u ON u.id=c.user_id
                LEFT JOIN squares q ON q.id=c.square_id LEFT JOIN users a ON a.id=c.approved_by
                LEFT JOIN cash_session_fundings f ON f.cash_session_id=c.id
                LEFT JOIN treasury_postings t ON t.cash_session_funding_id=f.id
                WHERE c.id=session_value FOR UPDATE;
            SQL;
        $sql = strtr($sql, ['__SOURCE_WATERMARK__'=>CashRefundPermitIssuer::watermarkSql(), '__SNAPSHOT__' => $snapshot, '__SESSION_TYPE__' => strtoupper(bin2hex(CashSession::class))]);
        $permission = <<<'SQL'
            (EXISTS (SELECT 1 FROM model_has_permissions m WHERE m.permission_id = q.id
                AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__')
                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                    WHERE rp.permission_id = q.id AND m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'))
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace('__USER_TYPE__', strtoupper(bin2hex(User::class)),
            str_replace('__PERMISSION__', $permission, $sql)));
    }

    public function open(User $collector, int $minor, ?int $square, ?string $notes,
        ?User $issuer = null, ?int $account = null, ?string $reference = null, ?string $evidence = null,
        ?GatedTreasuryOpeningFundingWriter $writer = null,?string $lifecyclePermit=null,?string $lifecyclePayload=null): CashSession
    {
        if ($issuer !== null && ($writer === null || ! $writer->allowsFunding($account, (int) $collector->id, (int) $issuer->id, $reference))) {
            throw new \DomainException('gated_collector_funding_writer_required');
        }
        if ($issuer!==null) {
            [$uuid,$permit]=$writer->operationAuthority();
            $document=app(TreasuryOpeningFundingPermitIssuer::class)->locked($issuer,TreasuryOpeningFundingPermitIssuer::FUND,[
                'account_id'=>$account,'collector_id'=>(int)$collector->id,'amount_minor'=>$minor,'reference'=>$reference,'evidence'=>$evidence,
                'square_id'=>$square,'notes'=>$notes],$uuid);
            $evidence=json_encode(['permit'=>$permit,'payload'=>CashRefundPermitIssuer::payload($document)],JSON_THROW_ON_ERROR);
        }
        if ($issuer===null) $evidence=self::lifecycleEnvelope($lifecyclePermit,$lifecyclePayload);
        try {
            $session = $this->call($issuer === null ? 'open' : 'fund', null, (int) ($issuer ?? $collector)->id,
                (int) $collector->id, $square, $minor, $account, $reference, $evidence, $notes);
        } catch (\Throwable $error) {
            if ($issuer===null) throw new \DomainException('cash_session_lifecycle_permit_rejected',0,$error);
            throw new \DomainException('collector_funding_permit_rejected',0,$error);
        }
        if ($issuer!==null) {
            $operation=DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->lockForUpdate()->sole();
            FinancialWriteGate::recordRegistryWrite(FinancialWriteGate::currentContext(),$uuid,$operation->payload_hash,1);
        }
        if ((int) $session->user_id !== (int) $collector->id || (int) ($session->square_id ?? 0) !== (int) ($square ?? 0)
            || $session->opening_amount !== Cash::sessionDecimal($minor) || $session->opening_notes !== $notes || ! $session->isOpen()) {
            throw new \DomainException('cash_session_routine_mismatch');
        }
        return $session;
    }

    public static function lifecyclePayload(string $action,User $actor,?int $session,array $document): string
    {
        $context=FinancialWriteGate::currentContext();
        $watermark=json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,
            true,512,JSON_THROW_ON_ERROR);
        return CashRefundPermitIssuer::payload(['operation'=>'cash_session_'.$action,'scope'=>'water','currency'=>'YER',
            'actor_id'=>(int)$actor->id,'session_id'=>$session,'effective_on'=>$context['effective_on'],
            'period_id'=>$context['period_id'],'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
            'document'=>$document,'source_watermark'=>$watermark]);
    }

    private static function lifecycleEnvelope(?string $permit,?string $payload): string
    {
        if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/',$permit) || $payload===null) {
            throw new \DomainException('cash_session_lifecycle_independent_permit_required');
        }
        return json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR);
    }

    public static function decisionPayload(CashSession $session, User $actor, bool $approve, ?string $notes): string
    {
        $context=FinancialWriteGate::currentContext();
        $driver=$session->getConnection()->getDriverName();
        $minor=fn(string $field)=>Cash::stored($session->getRawOriginal($field),$driver,\App\Support\DecimalDomain::D14,true);
        return CashRefundPermitIssuer::payload(['operation'=>'cash_session_decision','scope'=>'water','currency'=>'YER',
            'actor_id'=>(int)$actor->id,'session_id'=>(int)$session->id,'action'=>$approve?'approve':'reject',
            'effective_on'=>$context['effective_on'],'period_id'=>$context['period_id'],
            'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
            'document'=>['collector_id'=>(int)$session->user_id,'session_date'=>$session->session_date->toDateString(),
                'expected_minor'=>$minor('expected_amount'),'counted_minor'=>$minor('counted_amount'),
                'variance_minor'=>$minor('variance_amount'),'closed_at'=>$session->getRawOriginal('closed_at'),
                'notes'=>$notes,'state'=>$session->getRawOriginal('state')]]);
    }

    public function transition(CashSession $expected, User $actor, string $action, ?int $minor, ?string $notes,
        ?string $permit=null,?string $payload=null): bool
    {
        $evidence=$action==='close' ? self::lifecycleEnvelope($permit,$payload) : null;
        if ($action!=='close') {
            if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/',$permit) || $payload===null) {
                throw new \DomainException('cash_session_decision_independent_permit_required');
            }
            $evidence=json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR);
        }
        try {
            $actual = $this->call($action, (int) $expected->id, (int) $actor->id, null, null, $minor, null, null, $evidence, $notes);
        } catch (\PDOException $error) {
            if ($action==='close') throw new \DomainException('cash_session_lifecycle_permit_rejected',0,$error);
            throw new \DomainException('cash_session_decision_permit_rejected',0,$error);
        }
        foreach ($expected->getDirty() as $key => $value) {
            if ($key === 'updated_at') continue;
            $stored = $actual->getAttributes()[$key] ?? null;
            $matches = match ($key) {
                'approved_by' => (int) $stored === (int) $value,
                'expected_amount', 'counted_amount', 'variance_amount' => Cash::stored($stored, DB::getDriverName(), signed: true)
                    === Cash::stored($value, DB::getDriverName(), signed: true),
                default => $stored === $value,
            };
            if (! $matches) throw new \DomainException('cash_session_routine_mismatch');
        }
        $expected->setRawAttributes($actual->getAttributes(), true);
        return true;
    }

    private function call(string $action, ?int $id, int $actor, ?int $collector, ?int $square, ?int $minor,
        ?int $account, ?string $reference, ?string $evidence, ?string $notes): CashSession
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',', array_fill(0, 13, '?')).')');
        try {
            $statement->execute([$context['period_id'], $action, $id, $actor, $collector, $square, $minor,
                $account, $reference, $evidence, $notes, $context['effective_on'], now()->utc()->format('Y-m-d H:i:s')]);
            $sessionId=null;
            do {
                if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (array_key_exists('id',$row)) $sessionId=(int)$row['id'];
                }
            } while ($statement->nextRowset());
            if ($sessionId===null) throw new \DomainException('cash_session_routine_mismatch');
        } finally {
            $statement->closeCursor();
        }
        return CashSession::query()->findOrFail($sessionId);
    }
}
