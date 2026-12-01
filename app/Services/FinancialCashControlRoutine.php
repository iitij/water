<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Candidate-only source creation. PHP writers still prove exact audit,
 * source fingerprints, reserves, registry membership and operation identity.
 * EXECUTE alone does not establish business authorization. */
final class FinancialCashControlRoutine
{
    public const NAME = 'financial_record_cash_control';

    public static function enabled(): bool
    {
        return is_string(config('database.financial_runtime_identity'))
            && config('database.financial_runtime_identity') !== '';
    }

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Cash control routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_kind VARCHAR(16), IN p_actor BIGINT UNSIGNED,
             IN p_target BIGINT UNSIGNED, IN p_minor BIGINT, IN p_balance BIGINT,
             IN p_hash VARCHAR(64), IN p_reference VARCHAR(150), IN p_evidence TEXT,
             IN p_accept TINYINT, IN p_classification VARCHAR(40), IN p_reason VARCHAR(500),
             IN p_day DATE, IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE v_scope VARCHAR(64) DEFAULT NULL;
                DECLARE v_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_lock BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_account BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_count BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_review BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_counter BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_counted BIGINT DEFAULT NULL;
                DECLARE v_book BIGINT DEFAULT NULL;
                DECLARE v_variance BIGINT DEFAULT NULL;
                DECLARE v_opening BIGINT DEFAULT NULL;
                DECLARE v_actual DECIMAL(65,0) DEFAULT NULL;
                DECLARE v_observed DATETIME DEFAULT NULL;
                DECLARE v_count_hash VARCHAR(64) DEFAULT NULL;
                DECLARE v_document BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_posting BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_session BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_collector BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_proposer BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_approval BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_approved_by BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_proposal JSON DEFAULT NULL;
                DECLARE v_entity VARCHAR(191) DEFAULT NULL;
                DECLARE v_uuid VARCHAR(36) DEFAULT NULL;
                DECLARE v_ref VARCHAR(150) DEFAULT NULL;
                DECLARE v_evidence TEXT;
                DECLARE v_recovery BIGINT DEFAULT NULL;
                DECLARE v_shortage BIGINT DEFAULT NULL;
                DECLARE v_prior DECIMAL(65,0) DEFAULT NULL;
                DECLARE v_loss_source JSON;
                DECLARE v_prior_proof JSON;
                DECLARE v_loss_reason TEXT;
                DECLARE v_loss_payload TEXT;
                DECLARE v_loss_proposal BIGINT UNSIGNED;
                DECLARE v_recovery_count INT;
                DECLARE decision_ticket VARCHAR(64);
                DECLARE decision_payload LONGTEXT;
                DECLARE decision_doc JSON;
                DECLARE decision_epoch BIGINT UNSIGNED;
                DECLARE decision_version BIGINT UNSIGNED;
                DECLARE recovery_ticket VARCHAR(64);
                DECLARE recovery_payload LONGTEXT;
                DECLARE recovery_doc JSON;
                DECLARE recovery_tail LONGTEXT;
                DECLARE recovery_epoch BIGINT UNSIGNED;
                DECLARE recovery_version BIGINT UNSIGNED;
                DECLARE adjustment_ticket VARCHAR(64);
                DECLARE adjustment_payload LONGTEXT;
                DECLARE adjustment_doc JSON;
                DECLARE adjustment_uuid VARCHAR(36);
                DECLARE adjustment_epoch BIGINT UNSIGNED;
                DECLARE adjustment_version BIGINT UNSIGNED;
                DECLARE observed_audit BIGINT UNSIGNED;
                DECLARE reviewed_audit BIGINT UNSIGNED;
                DECLARE source_bytes LONGTEXT;
                DECLARE source_hash VARCHAR(64);
                DECLARE registry_bytes LONGTEXT;
                DECLARE count_reference VARCHAR(150);
                DECLARE count_evidence TEXT;
                DECLARE review_evidence TEXT;
                DECLARE review_actor BIGINT UNSIGNED;
                SAVEPOINT water_cash_control;
                ROLLBACK TO SAVEPOINT water_cash_control;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_cash_control;
                        RELEASE SAVEPOINT water_cash_control;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor > 0 AND p_target > 0 AND p_recorded IS NOT NULL
                        AND p_day = DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND BINARY p_kind IN (BINARY 'count', BINARY 'review', BINARY 'adjust', BINARY 'recover', BINARY 'propose_recover', BINARY 'propose_loss', BINARY 'approve_loss'), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash control request invalid';
                    END IF;
                    SELECT scope_key INTO v_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO v_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND p_day >= start_on AND p_day < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures WHERE period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands WHERE period_id = p_period AND action = 'approve' FOR UPDATE)
                        FOR UPDATE;
                    SELECT id INTO v_lock FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF v_scope IS NULL OR v_period IS NULL OR v_lock IS NULL
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                            WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                            AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web') THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash control authority invalid';
                    END IF;
                    IF BINARY p_kind IN (BINARY 'propose_recover',BINARY 'propose_loss',BINARY 'approve_loss') THEN
                        IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=3,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage decision independent permit required';
                        END IF;
                        SET decision_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                        SET decision_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                        IF NOT COALESCE(REGEXP_LIKE(decision_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(decision_payload)
                            AND JSON_TYPE(JSON_EXTRACT(p_evidence,'$.binding'))='STRING',0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage decision independent permit required';
                        END IF;
                        SET decision_doc=CAST(decision_payload AS JSON);
                        SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.binding'));
                        SELECT fence_epoch INTO decision_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO decision_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                        IF NOT COALESCE(JSON_LENGTH(decision_doc)=10
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.operation'))=BINARY CONCAT('shortage_',p_kind)
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.scope'))=BINARY 'water'
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.currency'))=BINARY 'YER'
                            AND JSON_EXTRACT(decision_doc,'$.actor_id')=p_actor
                            AND JSON_EXTRACT(decision_doc,'$.session_id')=p_target
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.effective_on'))=BINARY CAST(p_day AS CHAR)
                            AND JSON_EXTRACT(decision_doc,'$.period_id')=p_period
                            AND JSON_EXTRACT(decision_doc,'$.period_version')=decision_version
                            AND JSON_EXTRACT(decision_doc,'$.fence_epoch')=decision_epoch
                            AND JSON_TYPE(JSON_EXTRACT(decision_doc,'$.document'))='OBJECT',0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage decision permit state invalid';
                        END IF;
                    END IF;
                    IF BINARY p_kind IN (BINARY 'propose_loss',BINARY 'approve_loss') THEN
                        IF NOT COALESCE(p_minor IS NULL AND p_balance IS NULL AND p_hash IS NULL
                            AND p_reference IS NULL AND p_accept IS NULL AND p_classification IS NULL
                            AND p_reason IS NULL AND JSON_VALID(p_evidence),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage loss request invalid';
                        END IF;
                        SET v_session=p_target;
                        SELECT user_id,approved_by,CAST(-variance_amount*100 AS SIGNED)
                            INTO v_collector,v_approved_by,v_shortage FROM cash_sessions
                            WHERE id=v_session AND state='approved' AND settlement_basis='physical_cash'
                            AND closed_at IS NOT NULL AND approved_at>=closed_at AND approved_at<=p_recorded
                            AND counted_amount>=0 AND expected_amount>=0
                            AND variance_amount=counted_amount-expected_amount AND variance_amount<0 FOR UPDATE;
                        SELECT a.id INTO v_approval FROM audit_events a JOIN cash_sessions c ON c.id=v_session
                            WHERE a.event='cash_session.approved' AND HEX(a.entity_type)='__SESSION_TYPE__'
                            AND BINARY a.entity_id=BINARY CAST(v_session AS CHAR) AND a.actor_user_id=v_approved_by
                            AND a.occurred_at<=p_recorded
                            AND JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.state'))='approved'
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.expected_amount')) AS DECIMAL(14,2))=c.expected_amount
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.counted_amount')) AS DECIMAL(14,2))=c.counted_amount
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.variance_amount')) AS DECIMAL(14,2))=c.variance_amount FOR UPDATE;
                        SELECT COALESCE(SUM(amount_minor),0),COUNT(*) INTO v_prior,v_recovery_count
                            FROM custody_shortage_recoveries WHERE cash_session_id=v_session FOR UPDATE;
                        IF NOT COALESCE(v_collector>0 AND v_approved_by>0 AND v_approved_by<>v_collector
                            AND p_actor<>v_collector AND v_approval>0 AND v_prior>=0 AND v_shortage>v_prior,0)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.custody_shortage_recovery_proposed'
                                AND JSON_EXTRACT(a.`after`,'$.session_id')=v_session
                                AND NOT EXISTS (SELECT 1 FROM custody_shortage_recoveries r WHERE r.proposal_id=a.id) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM custody_shortage_recoveries r
                                WHERE r.cash_session_id=v_session AND (r.effective_on>p_day OR r.count_approval_id<>v_approval) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.custody_shortage_loss_approved'
                                AND BINARY a.entity_id=BINARY CAST(v_session AS CHAR) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage loss source invalid';
                        END IF;
                        SET v_loss_source=JSON_OBJECT('session_id',v_session,'collector_id',v_collector,
                            'count_approval_id',v_approval,'shortage_minor',v_shortage);
                        IF BINARY p_kind=BINARY 'propose_loss' THEN
                            SET v_prior_proof=JSON_EXTRACT(p_evidence,'$.prior_recovery');
                            SET v_loss_reason=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.reason'));
                            SET v_evidence=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.evidence'));
                            IF NOT COALESCE(JSON_LENGTH(p_evidence)=3
                                AND CHAR_LENGTH(TRIM(v_loss_reason)) BETWEEN 10 AND 1000
                                AND CHAR_LENGTH(TRIM(v_evidence)) BETWEEN 10 AND 2000
                                AND ((v_recovery_count=0 AND JSON_TYPE(v_prior_proof)='NULL')
                                    OR (v_recovery_count>0 AND JSON_EXTRACT(v_prior_proof,'$.recovered_minor')=v_prior
                                        AND JSON_UNQUOTE(JSON_EXTRACT(v_prior_proof,'$.effective_on'))<=CAST(p_day AS CHAR))),0)
                                OR EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.custody_shortage_loss_proposed'
                                    AND BINARY a.entity_id=BINARY CAST(v_session AS CHAR) FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage loss proposal invalid';
                            END IF;
                            SET v_proposal=JSON_MERGE_PATCH(v_loss_source,JSON_OBJECT('proposed_by',p_actor,
                                'proposed_on',CAST(p_day AS CHAR),'reason',v_loss_reason,'evidence',v_evidence));
                            SET v_proposal=JSON_SET(v_proposal,'$.prior_recovery',v_prior_proof);
                        ELSE
                            SELECT a.id,a.actor_user_id,a.`after` INTO v_loss_proposal,v_proposer,v_proposal
                                FROM audit_events a WHERE a.event='financial.custody_shortage_loss_proposed'
                                AND a.entity_type='custody_shortage_loss' AND a.source='internal'
                                AND BINARY a.entity_id=BINARY CAST(v_session AS CHAR)
                                AND a.occurred_at<=p_recorded FOR UPDATE;
                            SET v_prior_proof=JSON_EXTRACT(v_proposal,'$.prior_recovery');
                            SET v_loss_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(v_loss_proposal>0 AND v_proposer>0 AND v_proposer NOT IN(p_actor,v_collector)
                                AND JSON_LENGTH(p_evidence)=1 AND JSON_VALID(v_loss_payload)
                                AND JSON_CONTAINS(v_proposal,v_loss_source)
                                AND JSON_EXTRACT(v_proposal,'$.proposed_by')=v_proposer
                                AND JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.proposed_on'))<=CAST(p_day AS CHAR)
                                AND ((v_recovery_count=0 AND JSON_TYPE(v_prior_proof)='NULL')
                                    OR (v_recovery_count>0 AND JSON_EXTRACT(v_prior_proof,'$.recovered_minor')=v_prior
                                        AND JSON_UNQUOTE(JSON_EXTRACT(v_prior_proof,'$.effective_on'))<=CAST(p_day AS CHAR)))
                                AND CAST(v_loss_payload AS JSON)=IF(v_recovery_count=0,
                                    JSON_ARRAY(v_loss_source,v_proposer,JSON_EXTRACT(v_proposal,'$.proposed_on'),
                                        JSON_EXTRACT(v_proposal,'$.reason'),JSON_EXTRACT(v_proposal,'$.evidence')),
                                    JSON_ARRAY(v_loss_source,v_proposer,JSON_EXTRACT(v_proposal,'$.proposed_on'),
                                        JSON_EXTRACT(v_proposal,'$.reason'),JSON_EXTRACT(v_proposal,'$.evidence'),v_prior_proof)),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage loss approval invalid';
                            END IF;
                            SET v_proposal=JSON_OBJECT('source',CONCAT('loss:',v_session),'minor',CAST(v_shortage-v_prior AS SIGNED),
                                'kind','confirmed_loss','treasury_minor',0,'proposed_by',v_proposer,'approved_by',p_actor,
                                'collector_id',v_collector,'evidence_hash',SHA2(v_loss_payload,256),
                                'proposal_id',v_loss_proposal,'approved_on',CAST(p_day AS CHAR));
                        END IF;
                        IF NOT COALESCE(CAST(JSON_EXTRACT(decision_doc,'$.document') AS JSON)=v_proposal,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage decision permit document mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(decision_ticket,CONCAT('shortage_',p_kind),p_actor,p_period,SHA2(decision_payload,256));
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,IF(BINARY p_kind=BINARY 'propose_loss','financial.custody_shortage_loss_proposed','financial.custody_shortage_loss_approved'),
                            'custody_shortage_loss',CAST(v_session AS CHAR),v_proposal,'internal',p_recorded,p_recorded,p_recorded);
                        SET v_document=LAST_INSERT_ID();
                    ELSEIF BINARY p_kind = BINARY 'propose_recover' THEN
                        IF NOT COALESCE(p_minor BETWEEN 1 AND 99999999999999 AND p_balance > 0
                            AND REGEXP_LIKE(p_hash,'^[0-9a-f]{64}$','c')
                            AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150
                            AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 10 AND 2000
                            AND REGEXP_LIKE(p_classification,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                            AND p_accept IS NULL AND p_reason IS NULL,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recovery proposal request invalid';
                        END IF;
                        SET v_session=p_target;
                        SET v_account=p_balance;
                        SELECT user_id,approved_by,CAST(-variance_amount*100 AS SIGNED)
                            INTO v_collector,v_approved_by,v_shortage FROM cash_sessions
                            WHERE id=v_session AND state='approved' AND settlement_basis='physical_cash'
                            AND closed_at IS NOT NULL AND approved_at>=closed_at AND approved_at<=p_recorded
                            AND counted_amount>=0 AND expected_amount>=0
                            AND variance_amount=counted_amount-expected_amount AND variance_amount<0 FOR UPDATE;
                        SELECT a.id INTO v_approval FROM audit_events a JOIN cash_sessions c ON c.id=v_session
                            WHERE a.event='cash_session.approved' AND HEX(a.entity_type)='__SESSION_TYPE__'
                            AND BINARY a.entity_id=BINARY CAST(v_session AS CHAR) AND a.actor_user_id=v_approved_by
                            AND a.occurred_at<=p_recorded
                            AND JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.state'))='approved'
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.expected_amount')) AS DECIMAL(14,2))=c.expected_amount
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.counted_amount')) AS DECIMAL(14,2))=c.counted_amount
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.variance_amount')) AS DECIMAL(14,2))=c.variance_amount FOR UPDATE;
                        SELECT COALESCE(SUM(amount_minor),0) INTO v_prior FROM custody_shortage_recoveries
                            WHERE cash_session_id=v_session FOR UPDATE;
                        IF NOT COALESCE(v_collector>0 AND v_approved_by>0 AND v_approved_by<>v_collector
                            AND p_actor<>v_collector AND v_approval>0 AND v_prior>=0 AND p_minor<=v_shortage-v_prior,0)
                            OR NOT EXISTS (SELECT 1 FROM treasury_accounts WHERE id=v_account AND channel='cash' AND opening_on<=p_day FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE a.entity_type='custody_shortage_loss'
                                AND BINARY a.entity_id=BINARY CAST(v_session AS CHAR) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.custody_shortage_recovery_proposed'
                                AND (BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.operation_uuid'))=BINARY p_classification
                                    OR BINARY JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.reference'))=BINARY p_reference
                                    OR (JSON_EXTRACT(a.`after`,'$.session_id')=v_session
                                        AND NOT EXISTS (SELECT 1 FROM custody_shortage_recoveries r WHERE r.proposal_id=a.id))) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference=BINARY p_reference FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference=BINARY p_reference FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_classification FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recovery proposal source invalid';
                        END IF;
                        SET v_entity=IF(EXISTS(SELECT 1 FROM audit_events a
                            WHERE a.event='financial.custody_shortage_recovery_proposed' AND a.entity_type='custody_shortage_recovery'
                            AND JSON_EXTRACT(a.`after`,'$.session_id')=v_session),
                            CONCAT(v_session,':',p_classification),CAST(v_session AS CHAR));
                        SET v_proposal=JSON_OBJECT('session_id',v_session,'collector_id',v_collector,
                            'count_approval_id',v_approval,'shortage_minor',v_shortage,'original_source_hash',p_hash,
                            'recovery_minor',p_minor,'account_id',v_account,'reference',p_reference,'evidence',p_evidence,
                            'operation_uuid',p_classification,'proposed_on',CAST(p_day AS CHAR),'proposed_by',p_actor);
                        IF NOT COALESCE(CAST(JSON_EXTRACT(decision_doc,'$.document') AS JSON)=v_proposal,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shortage decision permit document mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(decision_ticket,CONCAT('shortage_',p_kind),p_actor,p_period,SHA2(decision_payload,256));
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.custody_shortage_recovery_proposed','custody_shortage_recovery',v_entity,
                            v_proposal,'internal',p_recorded,p_recorded,p_recorded);
                        SET v_document=LAST_INSERT_ID();
                    ELSEIF BINARY p_kind = BINARY 'recover' THEN
                        IF p_minor IS NOT NULL OR p_balance IS NOT NULL OR p_hash IS NOT NULL OR p_reference IS NOT NULL
                            OR p_accept IS NOT NULL OR p_classification IS NOT NULL OR p_reason IS NOT NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recovery request invalid';
                        END IF;
                        IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Recovery independent permit required';
                        END IF;
                        SET recovery_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                        SET recovery_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                        IF NOT COALESCE(REGEXP_LIKE(recovery_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(recovery_payload),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Recovery independent permit required';
                        END IF;
                        SET recovery_doc=CAST(recovery_payload AS JSON);
                        SELECT actor_user_id, entity_id, `after` INTO v_proposer, v_entity, v_proposal
                            FROM audit_events WHERE id = p_target
                            AND BINARY event = BINARY 'financial.custody_shortage_recovery_proposed'
                            AND BINARY entity_type = BINARY 'custody_shortage_recovery' AND BINARY source = BINARY 'internal'
                            AND occurred_at <= p_recorded FOR UPDATE;
                        IF v_proposal IS NULL OR NOT COALESCE(
                            JSON_TYPE(JSON_EXTRACT(v_proposal,'$.session_id')) IN ('INTEGER','UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.collector_id')) IN ('INTEGER','UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.count_approval_id')) IN ('INTEGER','UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.account_id')) IN ('INTEGER','UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.proposed_by')) IN ('INTEGER','UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.shortage_minor')) IN ('INTEGER','UNSIGNED INTEGER')
                            AND (JSON_EXTRACT(v_proposal,'$.recovery_minor') IS NULL
                                OR JSON_TYPE(JSON_EXTRACT(v_proposal,'$.recovery_minor')) IN ('INTEGER','UNSIGNED INTEGER'))
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.reference')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.evidence')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(v_proposal,'$.operation_uuid')) = 'STRING',0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recovery proposal invalid';
                        END IF;
                        SET v_session = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.session_id'));
                        SET v_account = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.account_id'));
                        SET v_approval = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.count_approval_id'));
                        SET v_shortage = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.shortage_minor'));
                        SET v_recovery = COALESCE(JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.recovery_minor')),v_shortage);
                        SET v_uuid = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.operation_uuid'));
                        SET v_ref = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.reference'));
                        SET v_evidence = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.evidence'));
                        SELECT user_id, approved_by, CAST(-variance_amount * 100 AS SIGNED)
                            INTO v_collector, v_approved_by, v_variance FROM cash_sessions
                            WHERE id = v_session AND state = 'approved' AND settlement_basis = 'physical_cash'
                            AND closed_at IS NOT NULL AND approved_at >= closed_at AND approved_at <= p_recorded
                            AND counted_amount >= 0 AND expected_amount >= 0
                            AND variance_amount = counted_amount - expected_amount AND variance_amount < 0 FOR UPDATE;
                        SELECT COALESCE(SUM(amount_minor),0) INTO v_prior FROM custody_shortage_recoveries
                            WHERE cash_session_id = v_session FOR UPDATE;
                        IF NOT COALESCE(v_collector > 0 AND v_approved_by > 0 AND v_approved_by <> v_collector
                            AND v_proposer > 0 AND v_proposer <> v_collector AND v_proposer <> p_actor AND p_actor <> v_collector
                            AND v_proposer = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.proposed_by'))
                            AND v_collector = JSON_UNQUOTE(JSON_EXTRACT(v_proposal,'$.collector_id'))
                            AND v_shortage = v_variance AND v_prior >= 0 AND v_recovery BETWEEN 1 AND 99999999999999
                            AND v_recovery <= v_shortage - v_prior
                            AND REGEXP_LIKE(v_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                            AND (BINARY v_entity = BINARY CAST(v_session AS CHAR)
                                OR BINARY v_entity = BINARY CONCAT(v_session,':',v_uuid))
                            AND CHAR_LENGTH(TRIM(v_ref)) BETWEEN 3 AND 150
                            AND CHAR_LENGTH(TRIM(v_evidence)) BETWEEN 10 AND 2000,0)
                            OR NOT EXISTS (SELECT 1 FROM audit_events WHERE id = v_approval
                                AND BINARY event = BINARY 'cash_session.approved' AND HEX(entity_type) = '__SESSION_TYPE__'
                                AND BINARY entity_id = BINARY CAST(v_session AS CHAR) AND actor_user_id = v_approved_by
                                AND occurred_at <= p_recorded FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM audit_events WHERE BINARY entity_type = BINARY 'custody_shortage_loss'
                                AND BINARY entity_id = BINARY CAST(v_session AS CHAR) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM custody_shortage_recoveries WHERE proposal_id = p_target OR BINARY operation_uuid = BINARY v_uuid FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid = BINARY v_uuid FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM treasury_accounts WHERE id = v_account AND channel = 'cash'
                                AND opening_on <= p_day FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference = BINARY v_ref FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference = BINARY v_ref FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recovery source invalid';
                        END IF;
                        SELECT fence_epoch INTO recovery_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO recovery_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                        SET recovery_tail=JSON_UNQUOTE(JSON_EXTRACT(recovery_doc,'$.source_tail'));
                        IF NOT COALESCE(JSON_TYPE(JSON_EXTRACT(recovery_doc,'$.source_tail'))='STRING'
                            AND JSON_VALID(recovery_tail)
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(recovery_doc,'$.operation'))=BINARY 'custody_shortage_recovery'
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(recovery_doc,'$.scope'))=BINARY 'water'
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(recovery_doc,'$.currency'))=BINARY 'YER'
                            AND JSON_EXTRACT(recovery_doc,'$.actor_id')=p_actor
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(recovery_doc,'$.operation_uuid'))=BINARY v_uuid
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(recovery_doc,'$.effective_on'))=BINARY CAST(p_day AS CHAR)
                            AND JSON_EXTRACT(recovery_doc,'$.period_id')=p_period
                            AND JSON_EXTRACT(recovery_doc,'$.period_version')=recovery_version
                            AND JSON_EXTRACT(recovery_doc,'$.fence_epoch')=recovery_epoch
                            AND CAST(recovery_tail AS JSON)=JSON_ARRAY(v_session,v_approval,p_target,v_account,v_recovery,
                                CAST(p_day AS CHAR),v_ref,v_uuid,v_proposer,p_actor,v_evidence,
                                JSON_EXTRACT(v_proposal,'$.original_source_hash'))
                            AND BINARY CAST(JSON_EXTRACT(recovery_doc,'$.source_watermark') AS CHAR)=BINARY CAST(__SOURCE_WATERMARK__ AS CHAR),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Recovery permit state invalid';
                        END IF;
                        CALL financial_consume_operation_permit(recovery_ticket,'custody_shortage_recovery',p_actor,p_period,SHA2(recovery_payload,256));
                        INSERT INTO treasury_postings (treasury_account_id,kind,amount_minor,effective_on,evidence_reference,
                            posted_by,created_at,updated_at) VALUES (v_account,'custody_shortage_recovery',v_recovery,p_day,
                            v_ref,p_actor,p_recorded,p_recorded);
                        SET v_posting = LAST_INSERT_ID();
                        INSERT INTO custody_shortage_recoveries (cash_session_id,treasury_account_id,treasury_posting_id,
                            count_approval_id,proposal_id,proposed_by,approved_by,amount_minor,effective_on,reference,
                            operation_uuid,evidence,created_at,updated_at)
                            VALUES (v_session,v_account,v_posting,v_approval,p_target,v_proposer,p_actor,v_recovery,
                                p_day,v_ref,v_uuid,v_evidence,p_recorded,p_recorded);
                        SET v_document = LAST_INSERT_ID();
                        -- The independently signed tail preserves the original PHP JSON encoding,
                        -- including escaped Unicode and slashes, without changing any historical hash.
                        SET source_hash=SHA2(CONCAT('[',v_document,',',v_posting,',',SUBSTRING(recovery_tail,2)),256);
                        SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',v_uuid,'","scope":"water","period_id":',p_period,
                            ',"effective_on":"',p_day,'","epoch":',recovery_epoch,',"version":',recovery_version,
                            ',"legs":[{"source_type":"treasury_posting","source_id":"',v_posting,
                            '","leg":"treasury","amount_minor":"',v_recovery,'","currency":"YER","source_hash":"',source_hash,'"}]}');
                        CALL financial_record_operation(v_uuid,'water',p_period,p_day,recovery_epoch,recovery_version,
                            DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(registry_bytes,256),registry_bytes);
                    ELSE
                        IF BINARY p_kind IN (BINARY 'count',BINARY 'review') THEN
                            IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash observation independent permit required';
                            END IF;
                            SET decision_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET decision_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(REGEXP_LIKE(decision_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(decision_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash observation independent permit required';
                            END IF;
                            SET decision_doc=CAST(decision_payload AS JSON);
                            SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.document.evidence'));
                            SELECT fence_epoch INTO decision_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO decision_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            IF NOT COALESCE(JSON_LENGTH(decision_doc)=11
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.operation'))=BINARY CONCAT('cash_',p_kind)
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.scope'))=BINARY 'water'
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.currency'))=BINARY 'YER'
                                AND JSON_EXTRACT(decision_doc,'$.actor_id')=p_actor
                                AND JSON_EXTRACT(decision_doc,'$.target_id')=p_target
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(decision_doc,'$.effective_on'))=BINARY CAST(p_day AS CHAR)
                                AND JSON_EXTRACT(decision_doc,'$.period_id')=p_period
                                AND JSON_EXTRACT(decision_doc,'$.period_version')=decision_version
                                AND JSON_EXTRACT(decision_doc,'$.fence_epoch')=decision_epoch
                                AND BINARY CAST(JSON_EXTRACT(decision_doc,'$.source_watermark') AS CHAR)=BINARY CAST(__SOURCE_WATERMARK__ AS CHAR),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash observation permit state invalid';
                            END IF;
                        END IF;
                        IF BINARY p_kind=BINARY 'adjust' THEN
                            IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash adjustment independent permit required';
                            END IF;
                            SET adjustment_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET adjustment_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(REGEXP_LIKE(adjustment_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(adjustment_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash adjustment independent permit required';
                            END IF;
                            SET adjustment_doc=CAST(adjustment_payload AS JSON);
                            SET adjustment_uuid=JSON_UNQUOTE(JSON_EXTRACT(adjustment_doc,'$.operation_uuid'));
                            SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(adjustment_doc,'$.record.evidence'));
                        END IF;
                        IF NOT COALESCE(CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 10 AND 2000,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash observation evidence invalid';
                        END IF;
                        IF BINARY p_kind = BINARY 'count' THEN
                            SET v_account = p_target;
                        ELSE
                            SELECT id,treasury_account_id,counted_by,counted_minor,recorded_minor,variance_minor,observed_at,ledger_hash
                                INTO v_count,v_account,v_counter,v_counted,v_book,v_variance,v_observed,v_count_hash
                                FROM treasury_cash_counts WHERE id = p_target FOR UPDATE;
                        END IF;
                        SELECT opening_minor INTO v_opening FROM treasury_accounts WHERE id = v_account
                            AND channel = 'cash' AND opening_on <= p_day FOR UPDATE;
                        SELECT COALESCE(SUM(amount_minor),0) + v_opening INTO v_actual FROM treasury_postings
                            WHERE treasury_account_id = v_account FOR UPDATE;
                        IF v_opening IS NULL OR v_actual IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash observation account invalid';
                        END IF;
                        IF BINARY p_kind = BINARY 'count' THEN
                            IF NOT COALESCE(p_minor BETWEEN 0 AND 99999999999999 AND p_balance = v_actual
                                AND REGEXP_LIKE(p_hash,'^[0-9a-f]{64}$','c')
                                AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150,0)
                                OR p_accept IS NOT NULL OR p_classification IS NOT NULL OR p_reason IS NOT NULL
                                OR EXISTS (SELECT 1 FROM treasury_cash_counts WHERE BINARY reference = BINARY p_reference FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash observation invalid';
                            END IF;
                            IF NOT COALESCE(CAST(JSON_EXTRACT(decision_doc,'$.document') AS JSON)=JSON_OBJECT(
                                'treasury_account_id',v_account,'reference',p_reference,'counted_minor',p_minor,
                                'recorded_minor',p_balance,'variance_minor',p_minor-p_balance,'ledger_hash',p_hash,
                                'evidence',p_evidence,'counted_by',p_actor),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash count permit document mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(decision_ticket,'cash_count',p_actor,p_period,SHA2(decision_payload,256));
                            INSERT INTO treasury_cash_counts (treasury_account_id,reference,counted_minor,recorded_minor,
                                variance_minor,ledger_hash,evidence,counted_by,observed_at,created_at,updated_at)
                                VALUES (v_account,p_reference,p_minor,p_balance,p_minor-p_balance,p_hash,p_evidence,p_actor,
                                    p_recorded,p_recorded,p_recorded);
                            SET v_document = LAST_INSERT_ID();
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'treasury.cash_count_recorded','treasury_cash_count',CAST(v_document AS CHAR),
                                JSON_OBJECT('treasury_account_id',v_account,'reference',p_reference,'counted_minor',p_minor,
                                    'recorded_minor',p_balance,'variance_minor',p_minor-p_balance,'ledger_hash',p_hash,
                                    'evidence',p_evidence,'counted_by',p_actor,'observed_at',CAST(p_recorded AS CHAR)),
                                'internal',p_recorded,p_recorded,p_recorded);
                        ELSE
                            IF NOT COALESCE(v_count > 0 AND v_counter > 0 AND v_counter <> p_actor
                                AND v_observed <= p_recorded AND v_counted >= 0 AND v_book = v_actual
                                AND v_variance = v_counted - v_book,0)
                                OR p_minor IS NOT NULL OR p_balance IS NOT NULL OR p_hash IS NOT NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash review source invalid';
                            END IF;
                            IF BINARY p_kind = BINARY 'review' THEN
                                IF NOT COALESCE(p_accept IN (0,1),0) OR p_reference IS NOT NULL
                                    OR p_classification IS NOT NULL OR p_reason IS NOT NULL
                                    OR EXISTS (SELECT 1 FROM treasury_cash_count_reviews WHERE treasury_cash_count_id = v_count FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash review invalid';
                                END IF;
                                IF NOT COALESCE(CAST(JSON_EXTRACT(decision_doc,'$.document') AS JSON)=JSON_OBJECT(
                                    'treasury_cash_count_id',v_count,'reviewed_by',p_actor,
                                    'accepted',JSON_EXTRACT(IF(p_accept=1,'true','false'),'$'),'evidence',p_evidence,
                                    'ledger_hash',v_count_hash,'counted_minor',v_counted,'recorded_minor',v_book,
                                    'variance_minor',v_variance,'counted_by',v_counter),0) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash review permit document mismatch';
                                END IF;
                                CALL financial_consume_operation_permit(decision_ticket,'cash_review',p_actor,p_period,SHA2(decision_payload,256));
                                INSERT INTO treasury_cash_count_reviews (treasury_cash_count_id,reviewed_by,accepted,evidence,created_at,updated_at)
                                    VALUES (v_count,p_actor,p_accept,p_evidence,p_recorded,p_recorded);
                                SET v_document = LAST_INSERT_ID();
                                INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                VALUES (p_actor,'treasury.cash_count_reviewed','treasury_cash_count_review',CAST(v_document AS CHAR),
                                    JSON_OBJECT('treasury_cash_count_id',v_count,'reviewed_by',p_actor,
                                        'accepted',JSON_EXTRACT(IF(p_accept=1,'true','false'),'$'),'evidence',p_evidence,
                                        'financial_adjustment_created',JSON_EXTRACT('false','$')),
                                    'internal',p_recorded,p_recorded,p_recorded);
                            ELSE
                                SELECT id INTO v_review FROM treasury_cash_count_reviews WHERE treasury_cash_count_id = v_count
                                    AND accepted = 1 AND reviewed_by <> v_counter AND created_at >= v_observed
                                    AND created_at <= p_recorded FOR UPDATE;
                                IF v_review IS NULL OR p_accept IS NOT NULL OR NOT COALESCE(
                                    DATE(v_observed) = DATE(p_recorded)
                                    AND ((v_variance < 0 AND BINARY p_classification = BINARY 'confirmed_cash_loss')
                                    OR (v_variance > 0 AND BINARY p_classification = BINARY 'unattributed_cash_held'))
                                    AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150
                                    AND CHAR_LENGTH(TRIM(p_reason)) BETWEEN 20 AND 500,0)
                                    OR EXISTS (SELECT 1 FROM treasury_cash_counts WHERE treasury_account_id = v_account AND id > v_count FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_cash_adjustments WHERE treasury_cash_count_id = v_count
                                        OR BINARY reference = BINARY p_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_cash_counts WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference = BINARY p_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM cash_handovers WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference = BINARY p_reference FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash adjustment invalid';
                                END IF;
                                SELECT fence_epoch INTO adjustment_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                                SELECT version INTO adjustment_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                                SELECT reference,evidence INTO count_reference,count_evidence FROM treasury_cash_counts WHERE id=v_count FOR UPDATE;
                                SELECT reviewed_by,evidence INTO review_actor,review_evidence FROM treasury_cash_count_reviews WHERE id=v_review FOR UPDATE;
                                SELECT id INTO observed_audit FROM audit_events WHERE event='treasury.cash_count_recorded'
                                    AND entity_type='treasury_cash_count' AND BINARY entity_id=BINARY CAST(v_count AS CHAR)
                                    AND actor_user_id=v_counter AND source='internal' FOR UPDATE;
                                SELECT id INTO reviewed_audit FROM audit_events WHERE event='treasury.cash_count_reviewed'
                                    AND entity_type='treasury_cash_count_review' AND BINARY entity_id=BINARY CAST(v_review AS CHAR)
                                    AND actor_user_id=review_actor AND source='internal' FOR UPDATE;
                                IF NOT COALESCE(JSON_LENGTH(adjustment_doc)=14 AND observed_audit IS NOT NULL AND reviewed_audit IS NOT NULL
                                    AND REGEXP_LIKE(adjustment_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                                    AND JSON_CONTAINS(adjustment_doc,JSON_OBJECT('operation','cash_adjustment','scope','water','currency','YER',
                                        'actor_id',p_actor,'operation_uuid',adjustment_uuid,'effective_on',CAST(p_day AS CHAR),
                                        'period_id',p_period,'period_version',adjustment_version,'fence_epoch',adjustment_epoch,
                                        'ledger_hash',v_count_hash,'observed_id',observed_audit,'decision_id',reviewed_audit,
                                        'record',JSON_OBJECT('treasury_account_id',v_account,'treasury_cash_count_id',v_count,
                                            'treasury_cash_count_review_id',v_review,'amount_minor',v_variance,'classification',p_classification,
                                            'reference',p_reference,'reason',p_reason,'evidence',p_evidence,'approved_by',p_actor)))
                                    AND BINARY CAST(JSON_EXTRACT(adjustment_doc,'$.source_watermark') AS CHAR)=BINARY CAST(__SOURCE_WATERMARK__ AS CHAR),0)
                                    OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY adjustment_uuid FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cash adjustment permit state invalid';
                                END IF;
                                CALL financial_consume_operation_permit(adjustment_ticket,'cash_adjustment',p_actor,p_period,SHA2(adjustment_payload,256));
                                INSERT INTO treasury_cash_adjustments (treasury_account_id,treasury_cash_count_id,treasury_cash_count_review_id,
                                    amount_minor,classification,reference,reason,evidence,approved_by,adjusted_on,created_at,updated_at)
                                    VALUES (v_account,v_count,v_review,v_variance,p_classification,p_reference,p_reason,p_evidence,p_actor,
                                        p_day,p_recorded,p_recorded);
                                SET v_document = LAST_INSERT_ID();
                                INSERT INTO treasury_postings (treasury_account_id,treasury_cash_adjustment_id,kind,amount_minor,
                                    effective_on,evidence_reference,posted_by,created_at,updated_at) VALUES (v_account,v_document,
                                    'cash_count_adjustment',v_variance,p_day,p_reference,p_actor,p_recorded,p_recorded);
                                SET v_posting = LAST_INSERT_ID();
                                INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                VALUES (p_actor,'treasury.cash_count_adjusted','treasury_cash_adjustment',CAST(v_document AS CHAR),
                                    JSON_OBJECT('treasury_account_id',v_account,'treasury_cash_count_id',v_count,
                                        'treasury_cash_count_review_id',v_review,'amount_minor',v_variance,'classification',p_classification,
                                        'reference',p_reference,'reason',p_reason,'evidence',p_evidence,'approved_by',p_actor,
                                        'adjusted_on',CAST(p_day AS CHAR),'posting_id',v_posting,
                                        'subscriber_posting_created',JSON_EXTRACT('false','$')),
                                    'internal',p_recorded,p_recorded,p_recorded);
                                SET source_bytes=CONCAT('{"format":1,"posting_id":"',v_posting,'","kind":"cash_count_adjustment","account_id":"',v_account,
                                    '","amount_minor":"',v_variance,'","effective_on":"',p_day,'","reference":',JSON_QUOTE(p_reference),
                                    ',"actor_id":"',p_actor,'","source":{"adjustment_id":"',v_document,'","classification":',JSON_QUOTE(p_classification),
                                    ',"count_id":"',v_count,'","counted_by":"',v_counter,'","count_reference":',JSON_QUOTE(count_reference),
                                    ',"observed_at":',JSON_QUOTE(CAST(v_observed AS CHAR)),',"counted_minor":"',v_counted,'","recorded_minor":"',v_book,
                                    '","variance_minor":"',v_variance,'","ledger_hash":',JSON_QUOTE(v_count_hash),',"count_evidence":',JSON_QUOTE(count_evidence),
                                    ',"review_id":"',v_review,'","reviewed_by":"',review_actor,'","review_evidence":',JSON_QUOTE(review_evidence),
                                    ',"reason":',JSON_QUOTE(p_reason),',"evidence":',JSON_QUOTE(p_evidence),'},"currency":"YER"}');
                                SET source_hash=SHA2(source_bytes,256);
                                SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',adjustment_uuid,'","scope":"water","period_id":',p_period,
                                    ',"effective_on":"',p_day,'","epoch":',adjustment_epoch,',"version":',adjustment_version,
                                    ',"legs":[{"source_type":"treasury_posting","source_id":"',v_posting,
                                    '","leg":"treasury","amount_minor":"',v_variance,'","currency":"YER","source_hash":"',source_hash,'"}]}');
                                CALL financial_record_operation(adjustment_uuid,'water',p_period,p_day,adjustment_epoch,adjustment_version,
                                    DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(registry_bytes,256),registry_bytes);
                                IF v_variance>0 THEN
                                    INSERT INTO treasury_held_cash_liabilities (treasury_cash_adjustment_id,treasury_posting_id,operation_uuid,amount_minor,source_hash)
                                    VALUES (v_document,v_posting,adjustment_uuid,v_variance,source_hash);
                                END IF;
                            END IF;
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_cash_control;
                    SELECT v_document AS id,v_posting AS posting_id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace(
            ['__USER_TYPE__', '__SESSION_TYPE__','__SOURCE_WATERMARK__'],
            [strtoupper(bin2hex(User::class)), strtoupper(bin2hex(CashSession::class)),CashRefundPermitIssuer::watermarkSql()], $sql));
    }

    public static function observationAuthority(string $kind,int $target,int $actor,array $document,
        ?string $permit,?int $verifier): string
    {
        $context=FinancialWriteGate::currentContext();
        $watermark=json_decode(DB::selectOne('SELECT '.CashRefundPermitIssuer::watermarkSql().' AS evidence')->evidence,
            true,512,JSON_THROW_ON_ERROR);
        $payload=CashRefundPermitIssuer::payload(['operation'=>'cash_'.$kind,'scope'=>'water','currency'=>'YER',
            'actor_id'=>$actor,'target_id'=>$target,'effective_on'=>$context['effective_on'],
            'period_id'=>$context['period_id'],'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
            'document'=>$document,'source_watermark'=>$watermark]);
        if ($verifier!==null) return app(RefundSourcePermitIssuer::class)->issueLocked($verifier,$actor,
            $context['period_id'],$payload,'cash_'.$kind);
        if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/',$permit)) {
            throw new \DomainException('cash_observation_independent_permit_required');
        }
        return $payload;
    }

    public function count(array $record,string $permit,string $payload): int
    {
        try {
            [$id]=$this->call('count',(int)$record['counted_by'],(int)$record['treasury_account_id'],
                (int)$record['counted_minor'],(int)$record['recorded_minor'],$record['ledger_hash'],
                $record['reference'],json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            throw new \DomainException('cash_observation_permit_rejected',0,$error);
        }
        $this->verify('treasury_cash_counts', $id, $record);
        return $id;
    }

    public function review(array $record,string $permit,string $payload): int
    {
        try {
            [$id]=$this->call('review',(int)$record['reviewed_by'],(int)$record['treasury_cash_count_id'],
                evidence:json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR),accept:(int)$record['accepted']);
        } catch (\Throwable $error) {
            throw new \DomainException('cash_observation_permit_rejected',0,$error);
        }
        $this->verify('treasury_cash_count_reviews', $id, $record);
        return $id;
    }

    public function adjust(array $record, string $date, GatedCashCountAdjustmentWriter $writer): array
    {
        if (! $writer->allowsMutation((int) $record['treasury_cash_count_id'], (int) $record['approved_by'])) {
            throw new \DomainException('gated_cash_count_adjustment_writer_required');
        }
        [$uuid,$permit,$payload]=$writer->operationAuthority();
        try {
            [$id,$posting]=$this->call('adjust',(int)$record['approved_by'],(int)$record['treasury_cash_count_id'],
                reference:$record['reference'],evidence:json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR),
                classification:$record['classification'],reason:$record['reason'],date:$date);
        } catch (\Throwable $error) {
            throw new \DomainException('cash_adjustment_permit_rejected',0,$error);
        }
        $operation=DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite(FinancialWriteGate::currentContext(),$uuid,$operation->payload_hash,1);
        $this->verify('treasury_cash_adjustments', $id, $record + ['adjusted_on' => $date]);
        return [$id, $posting];
    }

    /** Canonical authority for exactly one immutable shortage decision. The verifier
     * reconstructs the whole document from the same locked service prerequisites. */
    public static function decisionPayload(string $kind,int $session,int $actor,array $document): string
    {
        $context=FinancialWriteGate::currentContext();
        return CashRefundPermitIssuer::payload(['operation'=>'shortage_'.$kind,'scope'=>'water','currency'=>'YER',
            'actor_id'=>$actor,'session_id'=>$session,'effective_on'=>$context['effective_on'],
            'period_id'=>$context['period_id'],'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],
            'document'=>$document]);
    }

    public static function authorizeDecision(string $kind,int $session,int $actor,array $document,?string $permit,?int $verifier): string
    {
        $payload=self::decisionPayload($kind,$session,$actor,$document);
        if ($verifier!==null) {
            return app(RefundSourcePermitIssuer::class)->issueLocked($verifier,$actor,
                FinancialWriteGate::currentContext()['period_id'],$payload,'shortage_'.$kind);
        }
        if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/',$permit)) {
            throw new \DomainException('shortage_decision_independent_permit_required');
        }
        return $payload;
    }

    public function shortageLoss(string $kind, int $session, int $actor, array $binding,string $permit,string $payload): \App\Models\AuditEvent
    {
        if (! in_array($kind, ['propose_loss', 'approve_loss'], true)) {
            throw new \DomainException('shortage_loss_input');
        }
        try {
            [$id]=$this->call($kind,$actor,$session,evidence:json_encode(['permit'=>$permit,'payload'=>$payload,
                'binding'=>json_encode($binding,JSON_THROW_ON_ERROR)],JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            throw new \DomainException('shortage_decision_permit_rejected',0,$error);
        }
        return \App\Models\AuditEvent::query()->findOrFail($id);
    }

    public function proposeRecovery(array $intent,string $permit,string $payload): \App\Models\AuditEvent
    {
        try {
            [$id]=$this->call('propose_recover',$intent['proposed_by'],$intent['session_id'],
                $intent['recovery_minor'],$intent['account_id'],$intent['original_source_hash'],$intent['reference'],
                json_encode(['permit'=>$permit,'payload'=>$payload,'binding'=>$intent['evidence']],JSON_THROW_ON_ERROR),
                classification:$intent['operation_uuid'],date:$intent['proposed_on']);
        } catch (\Throwable $error) {
            throw new \DomainException('shortage_decision_permit_rejected',0,$error);
        }
        return \App\Models\AuditEvent::query()->findOrFail($id);
    }

    public function recover(int $proposal, int $actor, string $date, string $uuid, string $permit, string $payload): array
    {
        try {
            $result=$this->call('recover',$actor,$proposal,
                evidence:json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR),date:$date);
        } catch (\Throwable $error) {
            throw new \DomainException('shortage_recovery_permit_rejected',0,$error);
        }
        $operation=DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite(FinancialWriteGate::currentContext(),$uuid,$operation->payload_hash,1);
        return $result;
    }

    private function call(string $kind, int $actor, int $target, ?int $minor = null, ?int $balance = null,
        ?string $hash = null, ?string $reference = null, ?string $evidence = null, ?int $accept = null,
        ?string $classification = null, ?string $reason = null, ?string $date = null): array
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if ($date !== null && $context['effective_on'] !== $date) throw new \DomainException('cash_control_date_mismatch');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',', array_fill(0, 14, '?')).')');
        try {
            $statement->execute([$context['period_id'], $kind, $actor, $target, $minor, $balance, $hash, $reference,
                $evidence, $accept, $classification, $reason, $context['effective_on'], now()->utc()->format('Y-m-d H:i:s')]);
            $result=null;
            do {
                if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (array_key_exists('id',$row) && array_key_exists('posting_id',$row)) $result=$row;
                }
            } while ($statement->nextRowset());
            if ($result===null || (int)$result['id']<=0) throw new \DomainException('cash_control_result_missing');
            return [(int)$result['id'],$result['posting_id']===null?null:(int)$result['posting_id']];
        } finally {
            $statement->closeCursor();
        }
    }

    private function verify(string $table, int $id, array $record): void
    {
        $row = DB::table($table)->where('id', $id)->lockForUpdate()->sole();
        foreach ($record as $key => $value) {
            if ((string) $row->$key !== (string) $value) throw new \DomainException('cash_control_result_mismatch');
        }
    }
}
