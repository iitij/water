<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Candidate MySQL source writer. The outer gate still reconstructs registry,
 * audit, liquidity and subscriber effects; EXECUTE is not business authority. */
final class FinancialHeldCashRoutine
{
    public const NAME = 'financial_record_held_cash';

    public static function enabled(): bool
    {
        return FinancialCashControlRoutine::enabled();
    }

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Held cash routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_kind VARCHAR(16), IN p_actor BIGINT UNSIGNED,
             IN p_target BIGINT UNSIGNED, IN p_assignment VARCHAR(36), IN p_uuid VARCHAR(36),
             IN p_other BIGINT UNSIGNED, IN p_minor BIGINT, IN p_reference VARCHAR(150),
             IN p_evidence TEXT, IN p_day DATE, IN p_recorded DATETIME, IN p_stamp VARCHAR(27))
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE v_scope VARCHAR(64) DEFAULT NULL;
                DECLARE v_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_lock BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_lot BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_adjustment BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_posting BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_account BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_counter BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_adjuster BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_assigner BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_subscriber BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_total BIGINT DEFAULT NULL;
                DECLARE v_assigned BIGINT DEFAULT NULL;
                DECLARE v_source_day DATE DEFAULT NULL;
                DECLARE v_assignment_day DATE DEFAULT NULL;
                DECLARE v_hash VARCHAR(64) DEFAULT NULL;
                DECLARE v_assignment VARCHAR(36) DEFAULT NULL;
                DECLARE v_executor BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_authorizer BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_auth_amount BIGINT DEFAULT NULL;
                DECLARE v_auth_day DATE DEFAULT NULL;
                DECLARE v_auth_stamp VARCHAR(27) DEFAULT NULL;
                DECLARE v_auth_ref VARCHAR(150) DEFAULT NULL;
                DECLARE v_paid DECIMAL(65,0) DEFAULT 0;
                DECLARE v_credit DECIMAL(65,0) DEFAULT 0;
                DECLARE v_pending DECIMAL(65,0) DEFAULT 0;
                DECLARE v_used DECIMAL(65,0) DEFAULT 0;
                DECLARE v_cash DECIMAL(65,0) DEFAULT NULL;
                DECLARE v_result BIGINT UNSIGNED DEFAULT NULL;
                DECLARE authority_ticket VARCHAR(64);
                DECLARE authority_payload LONGTEXT;
                DECLARE authority_doc JSON;
                DECLARE authority_kind VARCHAR(32);
                DECLARE authority_epoch BIGINT UNSIGNED;
                DECLARE authority_version BIGINT UNSIGNED;
                DECLARE assignment_source LONGTEXT;
                DECLARE assignment_hash VARCHAR(64);
                DECLARE payout_hash VARCHAR(64);
                DECLARE credit_ledger BIGINT UNSIGNED;
                DECLARE credit_ledger_hash VARCHAR(64);
                DECLARE credit_source_hash VARCHAR(64);
                DECLARE credit_allocation LONGTEXT;
                DECLARE credit_prior_hash VARCHAR(64);
                DECLARE credit_invoice BIGINT UNSIGNED DEFAULT 0;
                DECLARE credit_next_invoice BIGINT UNSIGNED;
                DECLARE registry_bytes LONGTEXT;
                DECLARE release_credit BIGINT UNSIGNED DEFAULT NULL;
                DECLARE release_revision BIGINT UNSIGNED DEFAULT NULL;
                DECLARE release_proposer BIGINT UNSIGNED DEFAULT NULL;
                DECLARE release_date DATE DEFAULT NULL;
                DECLARE release_hash VARCHAR(64) DEFAULT NULL;
                DECLARE release_amount DECIMAL(65,0) DEFAULT NULL;
                DECLARE release_applied DECIMAL(65,0) DEFAULT NULL;
                DECLARE release_total DECIMAL(65,0) DEFAULT NULL;
                DECLARE release_reserve DECIMAL(65,0) DEFAULT NULL;
                DECLARE release_pending DECIMAL(65,0) DEFAULT NULL;
                DECLARE release_proof JSON;
                DECLARE release_ticket VARCHAR(64);
                DECLARE release_payload LONGTEXT;
                DECLARE release_decision_minor BIGINT DEFAULT NULL;
                DECLARE release_previous BIGINT DEFAULT 0;
                DECLARE release_anchor BIGINT UNSIGNED DEFAULT NULL;
                DECLARE release_anchor_after BIGINT DEFAULT NULL;
                DECLARE release_expected_balance BIGINT DEFAULT NULL;
                DECLARE release_expected_pending BIGINT DEFAULT NULL;
                DECLARE release_expected_reserve BIGINT DEFAULT NULL;
                SAVEPOINT water_held_cash;
                ROLLBACK TO SAVEPOINT water_held_cash;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_held_cash;
                        RELEASE SAVEPOINT water_held_cash;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_day = DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND REGEXP_LIKE(p_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                        AND BINARY p_kind IN (BINARY 'recognize', BINARY 'assign', BINARY 'authorize',
                            BINARY 'cancel', BINARY 'payout', BINARY 'credit', BINARY 'release_propose', BINARY 'release_withdraw', BINARY 'release_decide', BINARY 'release_activate'),0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash request invalid';
                    END IF;
                    SELECT scope_key INTO v_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO v_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month,'-01')
                        AND next_on = DATE_ADD(start_on,INTERVAL 1 MONTH)
                        AND p_day >= start_on AND p_day < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures WHERE period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands WHERE period_id = p_period AND action = 'approve' FOR UPDATE)
                        FOR UPDATE;
                    SELECT id INTO v_lock FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF v_scope IS NULL OR v_period IS NULL OR v_lock IS NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash period invalid';
                    END IF;
                    IF BINARY p_kind IN (BINARY 'release_propose', BINARY 'release_withdraw', BINARY 'release_decide', BINARY 'release_activate') THEN
                        IF BINARY p_kind=BINARY 'release_activate' THEN
                            IF NOT COALESCE(JSON_VALID(p_evidence),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Independent held release verification required';
                            END IF;
                            SET release_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET release_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(JSON_LENGTH(p_evidence)=2 AND REGEXP_LIKE(release_ticket,'^[0-9a-f]{64}$','c')
                                AND JSON_VALID(release_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Independent held release verification required';
                            END IF;
                            IF NOT COALESCE(JSON_TYPE(release_payload)='ARRAY' AND JSON_LENGTH(release_payload)=13
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(release_payload,'$[0]'))=BINARY p_assignment
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(release_payload,'$[1]'))=BINARY p_uuid
                                AND JSON_EXTRACT(release_payload,'$[2]')=p_target
                                AND JSON_EXTRACT(release_payload,'$[3]')=p_other
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(release_payload,'$[11]'))=BINARY CAST(p_day AS CHAR)
                                AND JSON_TYPE(JSON_EXTRACT(release_payload,'$[12]'))='STRING',0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release permit payload invalid';
                            END IF;
                            CALL financial_consume_operation_permit(release_ticket,'held_release_activation',p_actor,p_period,SHA2(release_payload,256));
                            SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(release_payload,'$[12]'));
                        ELSE
                            IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release document independent permit required';
                            END IF;
                            SET authority_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET authority_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(REGEXP_LIKE(authority_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(authority_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release document independent permit required';
                            END IF;
                            SET authority_doc=CAST(authority_payload AS JSON);
                            SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(authority_doc,'$.document.evidence'));
                            SET authority_kind=CONCAT('held_',p_kind);
                            SELECT fence_epoch INTO authority_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO authority_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            IF NOT COALESCE(JSON_LENGTH(authority_doc)=11 AND JSON_CONTAINS(authority_doc,JSON_OBJECT(
                                'operation',authority_kind,'scope','water','currency','YER','actor_id',p_actor,
                                'credit_id',p_target,'account_id',p_other,'period_id',p_period,'period_version',authority_version,
                                'fence_epoch',authority_epoch,'effective_on',CAST(p_day AS CHAR))),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release document permit mismatch';
                            END IF;
                        END IF;
                        IF NOT COALESCE(p_actor>0 AND p_target>0 AND p_other>0 AND (BINARY p_kind IN (BINARY 'release_decide',BINARY 'release_activate') OR p_assignment IS NULL)
                            AND p_stamp IS NULL AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 20 AND 4000,0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND BINARY HEX(m.model_type)=BINARY '__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web' FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release actor invalid';
                        END IF;
                        SELECT c.id,c.subscriber_id,c.approved_by,c.amount*100,d.treasury_account_id,c.effective_on
                            INTO release_credit,v_subscriber,v_authorizer,release_amount,v_account,v_source_day
                            FROM treasury_held_cash_credits c
                            JOIN treasury_held_cash_assignments a ON BINARY a.operation_uuid=BINARY c.assignment_uuid
                            JOIN treasury_held_cash_liabilities l ON l.id=a.liability_id
                            JOIN treasury_cash_adjustments d ON d.id=l.treasury_cash_adjustment_id
                            JOIN treasury_accounts t ON t.id=d.treasury_account_id
                            WHERE c.id=p_target AND t.id=p_other AND BINARY t.channel=BINARY 'cash' AND t.opening_on<=p_day
                                AND c.effective_on<=p_day FOR UPDATE;
                        SELECT id,allocation_hash INTO release_revision,release_hash
                            FROM payment_allocation_revisions WHERE subscriber_id=v_subscriber
                            ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                        SELECT COALESCE(SUM(amount_minor),0),COALESCE(SUM(IF(invoice_id IS NULL,0,amount_minor)),0)
                            INTO release_total,release_applied FROM payment_allocations
                            WHERE revision_id=release_revision AND held_cash_credit_id=release_credit FOR UPDATE;
                        IF NOT COALESCE(release_credit=p_target AND release_revision>0 AND release_amount>0
                            AND release_total=release_amount AND release_applied BETWEEN 0 AND release_amount
                            AND REGEXP_LIKE(release_hash,'^[0-9a-f]{64}$','c'),0)
                            OR EXISTS (SELECT 1 FROM payment_allocations x LEFT JOIN invoices inv ON inv.id=x.invoice_id
                                WHERE x.revision_id=release_revision AND x.held_cash_credit_id=release_credit
                                AND x.invoice_id IS NOT NULL AND (inv.id IS NULL OR inv.subscriber_id<>v_subscriber
                                    OR inv.deleted_at IS NOT NULL OR inv.status IN ('draft','cancelled')) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release allocation source invalid';
                        END IF;
                        IF BINARY p_kind IN (BINARY 'release_decide',BINARY 'release_activate') THEN
                            -- Activation requires an independent, single-use permit.
                            -- The ordinary shadow decision never grants spending authority.
                            SELECT proposed_by,effective_on,amount_minor,recorded_balance_minor,pending_refunds_minor,protected_minor
                                INTO release_proposer,release_date,release_decision_minor,release_expected_balance,
                                    release_expected_pending,release_expected_reserve
                                FROM held_cash_release_proposals WHERE BINARY operation_uuid=BINARY p_assignment
                                    AND credit_id=release_credit AND treasury_account_id=p_other AND subscriber_id=v_subscriber
                                    AND revision_id=release_revision AND BINARY allocation_hash=BINARY release_hash
                                    AND applied_minor=release_applied AND period_id=p_period FOR UPDATE;
                            IF NOT COALESCE(release_proposer>0 AND release_proposer<>p_actor AND p_actor<>v_authorizer
                                AND release_date=p_day AND release_decision_minor>0 AND release_decision_minor<=release_applied,0)
                                OR p_minor IS NOT NULL OR p_reference IS NOT NULL
                                OR EXISTS (SELECT 1 FROM held_cash_release_withdrawals WHERE BINARY proposal_uuid=BINARY p_assignment FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM held_cash_release_journal WHERE BINARY proposal_uuid=BINARY p_assignment
                                    OR BINARY operation_uuid=BINARY p_uuid FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM held_cash_active_releases WHERE credit_id=release_credit FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_uuid FOR UPDATE)
                                OR NOT EXISTS (SELECT 1 FROM audit_events WHERE BINARY event=BINARY 'treasury.held_release_proposed'
                                    AND BINARY entity_type=BINARY 'held_cash_release_proposal' AND BINARY entity_id=BINARY p_assignment
                                    AND actor_user_id=release_proposer AND BINARY source=BINARY 'internal' FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release decision invalid';
                            END IF;
                            SELECT opening_minor + COALESCE((SELECT SUM(t.amount_minor) FROM treasury_postings t
                                WHERE t.treasury_account_id=p_other),0) INTO v_cash FROM treasury_accounts WHERE id=p_other FOR UPDATE;
                            SELECT COALESCE(SUM(f.amount*100),0) INTO release_pending FROM payment_refunds f
                                WHERE BINARY f.method=BINARY 'treasury_cash' AND NOT EXISTS
                                    (SELECT 1 FROM treasury_postings t WHERE t.payment_refund_id=f.id) FOR UPDATE;
                            SELECT COALESCE(SUM(amount_minor),0) INTO release_reserve FROM treasury_cash_adjustments
                                WHERE treasury_account_id=p_other AND BINARY classification=BINARY 'unattributed_cash_held' FOR UPDATE;
                            SET release_reserve=release_reserve-COALESCE((SELECT SUM(p.amount_minor)
                                FROM treasury_held_cash_payouts p JOIN treasury_held_cash_assignments a ON BINARY a.operation_uuid=BINARY p.assignment_uuid
                                JOIN treasury_held_cash_liabilities l ON l.id=a.liability_id
                                JOIN treasury_cash_adjustments d ON d.id=l.treasury_cash_adjustment_id
                                WHERE d.treasury_account_id=p_other),0)+COALESCE((SELECT SUM(
                                    CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.reserved_minor')) AS SIGNED))
                                FROM audit_events a WHERE BINARY a.event=BINARY 'financial.handover_surplus_reserved'
                                    AND JSON_EXTRACT(a.`after`,'$.account_id')=p_other),0);
                            IF NOT COALESCE(v_cash=release_expected_balance AND release_pending=release_expected_pending
                                AND release_reserve=release_expected_reserve AND v_cash-release_pending-release_reserve>=0,0)
                                OR EXISTS (SELECT 1 FROM treasury_postings WHERE treasury_account_id=p_other AND effective_on>p_day FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release decision stale';
                            END IF;
                            SELECT id,after_minor INTO release_anchor,release_anchor_after FROM held_cash_release_journal
                                WHERE credit_id=release_credit ORDER BY id DESC LIMIT 1 FOR UPDATE;
                            IF release_anchor IS NOT NULL THEN
                                SELECT LEAST(release_anchor_after,COALESCE(MIN(after_minor),release_anchor_after))
                                    INTO release_previous FROM held_cash_shadow_reinstatements WHERE journal_id=release_anchor FOR UPDATE;
                            END IF;
                            IF BINARY p_kind=BINARY 'release_activate' THEN
                                IF release_anchor IS NOT NULL OR release_previous<>0
                                    OR NOT COALESCE(JSON_EXTRACT(release_payload,'$[4]')=release_revision
                                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(release_payload,'$[5]'))=BINARY release_hash
                                    AND JSON_EXTRACT(release_payload,'$[6]')=release_decision_minor
                                    AND JSON_EXTRACT(release_payload,'$[7]')=release_applied
                                    AND JSON_EXTRACT(release_payload,'$[8]')=v_cash
                                    AND JSON_EXTRACT(release_payload,'$[9]')=release_pending
                                    AND JSON_EXTRACT(release_payload,'$[10]')=release_reserve,0) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release activation stale or shadow history exists';
                                END IF;
                            END IF;
                            IF NOT COALESCE(release_previous>=0 AND release_previous+release_decision_minor<=release_applied,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release decision capacity invalid';
                            END IF;
                            INSERT INTO held_cash_release_journal
                                (proposal_uuid,credit_id,treasury_account_id,revision_id,period_id,kind,amount_minor,applied_minor,
                                    before_minor,after_minor,allocation_hash,effective_on,operation_uuid,actor_id,evidence)
                                VALUES (p_assignment,release_credit,p_other,release_revision,p_period,'release',release_decision_minor,
                                    release_applied,release_previous,release_previous+release_decision_minor,release_hash,p_day,p_uuid,p_actor,p_evidence);
                            SET v_result=LAST_INSERT_ID();
                            SET release_proof=JSON_OBJECT('proposal_uuid',p_assignment,'credit_id',CAST(release_credit AS SIGNED),
                                'treasury_account_id',CAST(p_other AS SIGNED),'revision_id',CAST(release_revision AS SIGNED),
                                'period_id',CAST(p_period AS SIGNED),'kind','release','amount_minor',release_decision_minor,
                                'applied_minor',CAST(release_applied AS SIGNED),'before_minor',release_previous,
                                'after_minor',release_previous+release_decision_minor,'allocation_hash',release_hash,
                                'effective_on',CAST(p_day AS CHAR),'operation_uuid',p_uuid,'actor_id',CAST(p_actor AS SIGNED),'evidence',p_evidence);
                        ELSEIF BINARY p_kind=BINARY 'release_propose' THEN
                            IF NOT COALESCE(p_actor<>v_authorizer AND p_minor>0 AND p_minor<=release_applied
                                AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150,0)
                                OR EXISTS (SELECT 1 FROM held_cash_release_proposals WHERE BINARY operation_uuid=BINARY p_uuid OR BINARY reference=BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_uuid FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release proposal invalid';
                            END IF;
                            -- The stored proposal is non-operative. Derive its
                            -- monetary values, never accept them from the caller.
                            SELECT opening_minor + COALESCE((SELECT SUM(t.amount_minor) FROM treasury_postings t
                                WHERE t.treasury_account_id=p_other),0) INTO v_cash FROM treasury_accounts
                                WHERE id=p_other FOR UPDATE;
                            SELECT COALESCE(SUM(f.amount*100),0) INTO release_pending FROM payment_refunds f
                                WHERE BINARY f.method=BINARY 'treasury_cash' AND NOT EXISTS
                                    (SELECT 1 FROM treasury_postings t WHERE t.payment_refund_id=f.id) FOR UPDATE;
                            SELECT COALESCE(SUM(amount_minor),0) INTO release_reserve FROM treasury_cash_adjustments
                                WHERE treasury_account_id=p_other AND BINARY classification=BINARY 'unattributed_cash_held' FOR UPDATE;
                            SET release_reserve=release_reserve-COALESCE((SELECT SUM(p.amount_minor)
                                FROM treasury_held_cash_payouts p JOIN treasury_held_cash_assignments a ON BINARY a.operation_uuid=BINARY p.assignment_uuid
                                JOIN treasury_held_cash_liabilities l ON l.id=a.liability_id
                                JOIN treasury_cash_adjustments d ON d.id=l.treasury_cash_adjustment_id
                                WHERE d.treasury_account_id=p_other),0)+COALESCE((SELECT SUM(
                                    CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.reserved_minor')) AS SIGNED))
                                FROM audit_events a WHERE BINARY a.event=BINARY 'financial.handover_surplus_reserved'
                                    AND JSON_EXTRACT(a.`after`,'$.account_id')=p_other),0);
                            IF NOT COALESCE(release_reserve>=release_amount AND release_pending>=0
                                AND v_cash-release_pending-release_reserve>=0,0)
                                OR EXISTS (SELECT 1 FROM treasury_postings WHERE treasury_account_id=p_other AND effective_on>p_day FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release proposal liquidity invalid';
                            END IF;
                            INSERT INTO held_cash_release_proposals
                                (operation_uuid,credit_id,treasury_account_id,subscriber_id,revision_id,period_id,proposed_by,
                                allocation_hash,amount_minor,applied_minor,recorded_balance_minor,pending_refunds_minor,protected_minor,
                                effective_on,reference,evidence)
                                VALUES (p_uuid,release_credit,p_other,v_subscriber,release_revision,p_period,p_actor,
                                    release_hash,p_minor,release_applied,v_cash,release_pending,release_reserve,p_day,p_reference,p_evidence);
                            SET release_proof=JSON_OBJECT('operation_uuid',p_uuid,'credit_id',CAST(release_credit AS SIGNED),
                                'treasury_account_id',CAST(p_other AS SIGNED),'subscriber_id',CAST(v_subscriber AS SIGNED),
                                'revision_id',CAST(release_revision AS SIGNED),'period_id',CAST(p_period AS SIGNED),
                                'proposed_by',CAST(p_actor AS SIGNED),'allocation_hash',release_hash,'amount_minor',p_minor,
                                'applied_minor',CAST(release_applied AS SIGNED),'recorded_balance_minor',CAST(v_cash AS SIGNED),
                                'pending_refunds_minor',CAST(release_pending AS SIGNED),'protected_minor',CAST(release_reserve AS SIGNED),
                                'effective_on',CAST(p_day AS CHAR),'reference',p_reference,'evidence',p_evidence);
                        ELSE
                            SELECT proposed_by,effective_on INTO release_proposer,release_date
                                FROM held_cash_release_proposals WHERE BINARY operation_uuid=BINARY p_uuid AND credit_id=release_credit
                                    AND treasury_account_id=p_other AND subscriber_id=v_subscriber FOR UPDATE;
                            IF NOT COALESCE(release_proposer>0 AND release_proposer<>p_actor AND release_date<=p_day,0)
                                OR p_minor IS NOT NULL OR p_reference IS NOT NULL
                                OR EXISTS (SELECT 1 FROM held_cash_release_withdrawals WHERE BINARY proposal_uuid=BINARY p_uuid FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM held_cash_release_journal WHERE BINARY proposal_uuid=BINARY p_uuid FOR UPDATE)
                                OR NOT EXISTS (SELECT 1 FROM audit_events WHERE BINARY event=BINARY 'treasury.held_release_proposed'
                                    AND BINARY entity_type=BINARY 'held_cash_release_proposal' AND BINARY entity_id=BINARY p_uuid
                                    AND actor_user_id=release_proposer AND BINARY source=BINARY 'internal' FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release withdrawal invalid';
                            END IF;
                            INSERT INTO held_cash_release_withdrawals
                                (proposal_uuid,withdrawn_by,revision_id,period_id,allocation_hash,applied_minor,effective_on,evidence)
                                VALUES (p_uuid,p_actor,release_revision,p_period,release_hash,release_applied,p_day,p_evidence);
                            SET release_proof=JSON_OBJECT('proposal_uuid',p_uuid,'withdrawn_by',CAST(p_actor AS SIGNED),
                                'revision_id',CAST(release_revision AS SIGNED),'period_id',CAST(p_period AS SIGNED),
                                'allocation_hash',release_hash,'applied_minor',CAST(release_applied AS SIGNED),
                                'effective_on',CAST(p_day AS CHAR),'evidence',p_evidence);
                        END IF;
                        IF BINARY p_kind<>BINARY 'release_activate' THEN
                            IF NOT COALESCE(JSON_CONTAINS(JSON_EXTRACT(authority_doc,'$.document'),release_proof)
                                AND JSON_CONTAINS(release_proof,JSON_EXTRACT(authority_doc,'$.document')),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release document permit mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(authority_ticket,authority_kind,p_actor,p_period,SHA2(authority_payload,256));
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,CASE WHEN BINARY p_kind IN (BINARY 'release_decide',BINARY 'release_activate') THEN 'treasury.held_release_journal_recorded'
                                WHEN BINARY p_kind=BINARY 'release_propose' THEN 'treasury.held_release_proposed' ELSE 'treasury.held_release_withdrawn' END,
                                IF(BINARY p_kind IN (BINARY 'release_decide',BINARY 'release_activate'),'held_cash_release_journal','held_cash_release_proposal'),
                                p_uuid,release_proof,'internal',p_recorded,p_recorded,p_recorded);
                        IF BINARY p_kind=BINARY 'release_activate' THEN
                            INSERT INTO held_cash_active_releases (journal_id,credit_id,treasury_account_id)
                                VALUES (v_result,release_credit,p_other);
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                VALUES (p_actor,'treasury.held_release_activated','held_cash_active_release',p_uuid,
                                    JSON_OBJECT('journal_id',CAST(v_result AS SIGNED),'credit_id',CAST(release_credit AS SIGNED),
                                        'treasury_account_id',CAST(p_other AS SIGNED)),
                                    'internal',p_recorded,p_recorded,p_recorded);
                        END IF;
                    ELSEIF BINARY p_kind = BINARY 'recognize' THEN
                        IF NOT COALESCE(p_target > 0,0) OR p_actor IS NOT NULL OR p_assignment IS NOT NULL
                            OR p_other IS NOT NULL OR p_minor IS NOT NULL OR p_reference IS NOT NULL
                            OR p_evidence IS NOT NULL OR p_stamp IS NOT NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash recognition request invalid';
                        END IF;
                        SELECT a.id,t.id,t.amount_minor,e.source_hash INTO v_adjustment,v_posting,v_total,v_hash
                            FROM treasury_cash_adjustments a JOIN treasury_postings t ON t.treasury_cash_adjustment_id = a.id
                            JOIN financial_posting_operations o ON BINARY o.operation_uuid = BINARY p_uuid
                            JOIN financial_posting_events e ON e.operation_uuid = o.operation_uuid
                            WHERE a.id = p_target AND a.classification = 'unattributed_cash_held'
                            AND a.amount_minor > 0 AND t.amount_minor = a.amount_minor AND t.kind = 'cash_count_adjustment'
                            AND t.treasury_account_id = a.treasury_account_id AND t.effective_on = p_day
                            AND a.adjusted_on = p_day AND o.scope_key = 'water' AND o.period_id = p_period AND o.effective_on = p_day
                            AND e.scope_key = 'water' AND e.source_type = 'treasury_posting' AND e.leg = 'treasury'
                            AND BINARY e.source_id = BINARY CAST(t.id AS CHAR) AND e.currency = 'YER'
                            AND e.amount_minor = t.amount_minor AND REGEXP_LIKE(e.source_hash,'^[0-9a-f]{64}$','c')
                            AND NOT EXISTS (SELECT 1 FROM financial_posting_events x WHERE x.operation_uuid = o.operation_uuid AND x.id <> e.id)
                            FOR UPDATE;
                        IF v_adjustment IS NULL OR EXISTS (SELECT 1 FROM treasury_held_cash_liabilities
                            WHERE treasury_cash_adjustment_id = p_target OR treasury_posting_id = v_posting
                            OR BINARY operation_uuid = BINARY p_uuid FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash recognition source invalid';
                        END IF;
                        INSERT INTO treasury_held_cash_liabilities (treasury_cash_adjustment_id,treasury_posting_id,
                            operation_uuid,amount_minor,source_hash) VALUES (v_adjustment,v_posting,p_uuid,v_total,v_hash);
                        SET v_result = LAST_INSERT_ID();
                    ELSE
                        IF BINARY p_kind IN (BINARY 'assign', BINARY 'authorize', BINARY 'cancel', BINARY 'payout', BINARY 'credit') THEN
                            IF NOT COALESCE(JSON_VALID(p_evidence) AND JSON_LENGTH(p_evidence)=2,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Independent held authority permit required';
                            END IF;
                            SET authority_ticket=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.permit'));
                            SET authority_payload=JSON_UNQUOTE(JSON_EXTRACT(p_evidence,'$.payload'));
                            IF NOT COALESCE(REGEXP_LIKE(authority_ticket,'^[0-9a-f]{64}$','c') AND JSON_VALID(authority_payload),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Independent held authority permit required';
                            END IF;
                            SET authority_doc=CAST(authority_payload AS JSON);
                            SET p_evidence=JSON_UNQUOTE(JSON_EXTRACT(authority_doc,'$.evidence'));
                            SET authority_kind=CONCAT('held_',p_kind);
                        END IF;
                        IF NOT COALESCE(p_actor > 0 AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 20 AND 4000,0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web') THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash actor invalid';
                        END IF;
                        IF BINARY p_kind = BINARY 'assign' THEN
                            SET v_lot = p_target;
                            IF p_assignment IS NOT NULL OR p_stamp IS NOT NULL OR NOT COALESCE(p_other > 0,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash assignment request invalid';
                            END IF;
                        ELSE
                            IF p_target IS NOT NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash target invalid';
                            END IF;
                            IF BINARY p_kind = BINARY 'cancel' OR BINARY p_kind = BINARY 'payout' THEN
                                SELECT assignment_uuid,executor_id,authorized_by,amount_minor,effective_on,authorized_at_utc,reference
                                    INTO v_assignment,v_executor,v_authorizer,v_auth_amount,v_auth_day,v_auth_stamp,v_auth_ref
                                    FROM treasury_held_cash_payout_authorizations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE;
                                IF v_assignment IS NULL OR EXISTS (SELECT 1 FROM treasury_held_cash_payout_cancellations
                                    WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_held_cash_payouts WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE)
                                    OR NOT EXISTS (SELECT 1 FROM audit_events WHERE event = 'treasury.held_cash_payout_authorized'
                                        AND entity_type = 'held_cash_payout_authorization' AND BINARY entity_id = BINARY p_uuid
                                        AND actor_user_id = v_authorizer FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash authorization invalid';
                                END IF;
                            ELSE
                                SET v_assignment = p_assignment;
                            END IF;
                            SELECT liability_id,subscriber_id,approved_by,amount_minor,effective_on
                                INTO v_lot,v_subscriber,v_assigner,v_assigned,v_assignment_day
                                FROM treasury_held_cash_assignments WHERE BINARY operation_uuid = BINARY v_assignment FOR UPDATE;
                            IF v_lot IS NULL OR p_day < v_assignment_day THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash assignment missing';
                            END IF;
                        END IF;
                        SELECT l.amount_minor,t.treasury_account_id,t.effective_on,a.approved_by,c.counted_by,l.source_hash
                            INTO v_total,v_account,v_source_day,v_adjuster,v_counter,v_hash
                            FROM treasury_held_cash_liabilities l JOIN treasury_cash_adjustments a ON a.id = l.treasury_cash_adjustment_id
                            JOIN treasury_cash_counts c ON c.id = a.treasury_cash_count_id
                            JOIN treasury_postings t ON t.id = l.treasury_posting_id AND t.treasury_cash_adjustment_id = a.id
                            WHERE l.id = v_lot AND a.classification = 'unattributed_cash_held'
                            AND l.amount_minor = a.amount_minor AND l.amount_minor = t.amount_minor
                            AND t.kind = 'cash_count_adjustment' AND t.treasury_account_id = a.treasury_account_id FOR UPDATE;
                        IF NOT COALESCE(v_total > 0 AND p_day >= v_source_day,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash lot invalid';
                        END IF;
                        IF BINARY p_kind IN (BINARY 'assign',BINARY 'authorize',BINARY 'cancel',BINARY 'payout',BINARY 'credit') THEN
                            SELECT fence_epoch INTO authority_epoch FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                            SELECT version INTO authority_version FROM financial_periods WHERE id=p_period FOR UPDATE;
                            IF NOT COALESCE(JSON_LENGTH(authority_doc)=IF(BINARY p_kind=BINARY 'payout',21,18)
                                AND JSON_CONTAINS(authority_doc,JSON_OBJECT('operation',authority_kind,'scope','water','currency','YER',
                                    'actor_id',p_actor,'operation_uuid',p_uuid,'effective_on',CAST(p_day AS CHAR),'period_id',p_period,
                                    'period_version',authority_version,'fence_epoch',authority_epoch,'lot_id',v_lot,'original_hash',v_hash,
                                    'target_id',p_target,'assignment_uuid',p_assignment,'other_id',p_other,'amount_minor',p_minor,
                                    'reference',p_reference,'evidence',p_evidence))
                                AND BINARY CAST(JSON_EXTRACT(authority_doc,'$.source_watermark') AS CHAR)=BINARY CAST(__SOURCE_WATERMARK__ AS CHAR)
                                AND (BINARY p_kind<>BINARY 'payout' OR (JSON_EXTRACT(authority_doc,'$.account_id')=v_account
                                    AND REGEXP_LIKE(JSON_UNQUOTE(JSON_EXTRACT(authority_doc,'$.authorization_hash')),'^[0-9a-f]{64}$','c')
                                    AND REGEXP_LIKE(JSON_UNQUOTE(JSON_EXTRACT(authority_doc,'$.source_hash')),'^[0-9a-f]{64}$','c'))),0)
                                OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_uuid FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held authority permit state invalid';
                            END IF;
                            CALL financial_consume_operation_permit(authority_ticket,authority_kind,p_actor,p_period,SHA2(authority_payload,256));
                        END IF;
                        IF BINARY p_kind = BINARY 'cancel' THEN
                            IF p_assignment IS NOT NULL OR p_other IS NOT NULL OR p_minor IS NOT NULL OR p_reference IS NOT NULL
                                OR p_stamp IS NOT NULL OR p_actor = v_executor OR p_day < v_auth_day
                                OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash cancellation invalid';
                            END IF;
                            INSERT INTO treasury_held_cash_payout_cancellations (operation_uuid,cancelled_by,effective_on,evidence)
                                VALUES (p_uuid,p_actor,p_day,p_evidence);
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                VALUES (p_actor,'treasury.held_cash_payout_cancelled','held_cash_payout_authorization',p_uuid,
                                    JSON_OBJECT('operation_uuid',p_uuid,'cancelled_by',CAST(p_actor AS SIGNED),
                                        'effective_on',CAST(p_day AS CHAR),'evidence',p_evidence),
                                    'internal',p_recorded,p_recorded,p_recorded);
                        ELSE
                            IF NOT COALESCE(p_minor BETWEEN 1 AND 99999999999999
                                AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150
                                AND p_actor <> v_counter AND p_actor <> v_adjuster,0)
                                OR EXISTS (SELECT 1 FROM treasury_held_cash_assignments WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_held_cash_payout_authorizations WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_held_cash_payouts WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_held_cash_credits WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM cash_handovers WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM cash_session_fundings WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM treasury_cash_counts WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM payments WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM noncash_collection_claims WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash document identity invalid';
                            END IF;
                            IF BINARY p_kind = BINARY 'assign' THEN
                                SELECT COALESCE(SUM(amount_minor),0) INTO v_used FROM treasury_held_cash_assignments WHERE liability_id = v_lot FOR UPDATE;
                                IF p_minor > v_total - v_used
                                    OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id = p_other FOR UPDATE)
                                    OR EXISTS (SELECT 1 FROM treasury_held_cash_payout_authorizations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash assignment capacity invalid';
                                END IF;
                                SET assignment_source=CONCAT('{"format":1,"operation_uuid":"',p_uuid,'","liability_id":"',v_lot,
                                    '","original_hash":"',v_hash,'","subscriber_id":"',p_other,'","approved_by":"',p_actor,
                                    '","amount_minor":"',p_minor,'","effective_on":"',p_day,'","reference":',JSON_QUOTE(p_reference),
                                    ',"evidence":',JSON_QUOTE(p_evidence),',"currency":"YER"}');
                                SET assignment_hash=SHA2(assignment_source,256);
                                SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',p_uuid,'","scope":"water","period_id":',p_period,
                                    ',"effective_on":"',p_day,'","epoch":',authority_epoch,',"version":',authority_version,
                                    ',"legs":[{"source_type":"held_cash_assignment","source_id":"',p_uuid,
                                    '","leg":"identified_liability","amount_minor":"',p_minor,'","currency":"YER","source_hash":"',assignment_hash,
                                    '"},{"source_type":"held_cash_assignment","source_id":"',p_uuid,'","leg":"unidentified_liability","amount_minor":"',-p_minor,
                                    '","currency":"YER","source_hash":"',assignment_hash,'"}]}');
                                CALL financial_record_operation(p_uuid,'water',p_period,p_day,authority_epoch,authority_version,
                                    DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(registry_bytes,256),registry_bytes);
                                INSERT INTO treasury_held_cash_assignments (operation_uuid,liability_id,subscriber_id,approved_by,
                                    amount_minor,effective_on,reference,evidence) VALUES (p_uuid,v_lot,p_other,p_actor,p_minor,p_day,p_reference,p_evidence);
                            ELSE
                                SELECT COALESCE(SUM(amount_minor),0) INTO v_paid FROM treasury_held_cash_payouts
                                    WHERE BINARY assignment_uuid = BINARY v_assignment FOR UPDATE;
                                SELECT COALESCE(SUM(amount * 100),0) INTO v_credit FROM treasury_held_cash_credits
                                    WHERE BINARY assignment_uuid = BINARY v_assignment FOR UPDATE;
                                SELECT COALESCE(SUM(a.amount_minor),0) INTO v_pending FROM treasury_held_cash_payout_authorizations a
                                    WHERE BINARY a.assignment_uuid = BINARY v_assignment
                                    AND NOT EXISTS (SELECT 1 FROM treasury_held_cash_payouts p WHERE p.operation_uuid = a.operation_uuid)
                                    AND NOT EXISTS (SELECT 1 FROM treasury_held_cash_payout_cancellations c WHERE c.operation_uuid = a.operation_uuid)
                                    FOR UPDATE;
                                IF p_actor = v_assigner OR p_minor > v_assigned - v_paid - v_credit
                                    OR (BINARY p_kind <> BINARY 'payout' AND p_minor > v_assigned - v_paid - v_credit - v_pending) THEN
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash discharge capacity invalid';
                                END IF;
                                IF BINARY p_kind = BINARY 'authorize' THEN
                                    IF NOT COALESCE(p_other > 0 AND p_other NOT IN (p_actor,v_assigner,v_counter,v_adjuster)
                                        AND REGEXP_LIKE(p_stamp,'^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[.][0-9]{6}Z$','c')
                                        AND REPLACE(SUBSTRING(p_stamp,1,19),'T',' ') = DATE_FORMAT(p_recorded,'%Y-%m-%d %H:%i:%s'),0)
                                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_other AND disabled_at IS NULL FOR UPDATE)
                                        OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                                            WHERE m.model_id = p_other AND HEX(m.model_type) = '__USER_TYPE__'
                                            AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web')
                                        OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE) THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash authorization authority invalid';
                                    END IF;
                                    INSERT INTO treasury_held_cash_payout_authorizations (operation_uuid,assignment_uuid,treasury_account_id,
                                        authorized_by,executor_id,amount_minor,effective_on,reference,evidence,authorized_at_utc)
                                        VALUES (p_uuid,v_assignment,v_account,p_actor,p_other,p_minor,p_day,p_reference,p_evidence,p_stamp);
                                    INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                        VALUES (p_actor,'treasury.held_cash_payout_authorized','held_cash_payout_authorization',p_uuid,
                                            JSON_OBJECT('operation_uuid',p_uuid,'assignment_uuid',v_assignment,'treasury_account_id',CAST(v_account AS SIGNED),
                                                'authorized_by',CAST(p_actor AS SIGNED),'executor_id',CAST(p_other AS SIGNED),
                                                'amount_minor',p_minor,'effective_on',CAST(p_day AS CHAR),'reference',p_reference,
                                                'evidence',p_evidence,'authorized_at_utc',p_stamp),
                                            'internal',p_recorded,p_recorded,p_recorded);
                                ELSEIF BINARY p_kind = BINARY 'payout' THEN
                                    IF NOT COALESCE(BINARY p_assignment = BINARY v_assignment AND p_actor = v_executor
                                        AND p_minor = v_auth_amount AND p_day = v_auth_day AND BINARY p_reference <> BINARY v_auth_ref
                                        AND BINARY p_stamp >= BINARY v_auth_stamp,0) OR p_other IS NOT NULL THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash payout authority invalid';
                                    END IF;
                                    SELECT a.opening_minor + COALESCE((SELECT SUM(t.amount_minor) FROM treasury_postings t
                                        WHERE t.treasury_account_id = a.id),0) INTO v_cash FROM treasury_accounts a
                                        WHERE a.id = v_account AND a.channel = 'cash' AND a.opening_on <= p_day FOR UPDATE;
                                    IF NOT COALESCE(v_cash >= p_minor,0) THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash payout liquidity invalid';
                                    END IF;
                                    SET payout_hash=JSON_UNQUOTE(JSON_EXTRACT(authority_doc,'$.source_hash'));
                                    SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',p_uuid,'","scope":"water","period_id":',p_period,
                                        ',"effective_on":"',p_day,'","epoch":',authority_epoch,',"version":',authority_version,
                                        ',"legs":[{"source_type":"held_cash_payout","source_id":"',p_uuid,
                                        '","leg":"identified_liability","amount_minor":"',-p_minor,'","currency":"YER","source_hash":"',payout_hash,
                                        '"},{"source_type":"held_cash_payout","source_id":"',p_uuid,'","leg":"treasury","amount_minor":"',-p_minor,
                                        '","currency":"YER","source_hash":"',payout_hash,'"}]}');
                                    CALL financial_record_operation(p_uuid,'water',p_period,p_day,authority_epoch,authority_version,
                                        DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(registry_bytes,256),registry_bytes);
                                    INSERT INTO treasury_held_cash_payouts (operation_uuid,assignment_uuid,approved_by,amount_minor,effective_on,reference,evidence)
                                        VALUES (p_uuid,v_assignment,p_actor,p_minor,p_day,p_reference,p_evidence);
                                    INSERT INTO treasury_postings (treasury_account_id,held_cash_payout_uuid,kind,amount_minor,effective_on,
                                        evidence_reference,posted_by,created_at,updated_at)
                                        VALUES (v_account,p_uuid,'held_cash_payout',-p_minor,p_day,p_reference,p_actor,p_recorded,p_recorded);
                                    INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                        VALUES (p_actor,'treasury.held_cash_paid','held_cash_payout',p_uuid,
                                            JSON_OBJECT('operation_uuid',p_uuid,'assignment_uuid',v_assignment,'approved_by',CAST(p_actor AS SIGNED),
                                                'amount_minor',p_minor,'effective_on',CAST(p_day AS CHAR),'reference',p_reference,'evidence',p_evidence),
                                            'internal',p_recorded,p_recorded,p_recorded);
                                ELSE
                                    IF NOT COALESCE(p_other = v_subscriber,0) OR p_stamp IS NOT NULL
                                        OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE)
                                        OR EXISTS (SELECT 1 FROM treasury_held_cash_payout_authorizations WHERE BINARY operation_uuid = BINARY p_uuid FOR UPDATE) THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Held cash credit identity invalid';
                                    END IF;
                                    INSERT INTO treasury_held_cash_credits (operation_uuid,assignment_uuid,subscriber_id,approved_by,amount,
                                        effective_on,reference,evidence) VALUES (p_uuid,v_assignment,v_subscriber,p_actor,p_minor / 100,p_day,p_reference,p_evidence);
                                    SET v_result = LAST_INSERT_ID();
                                    INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                                        VALUES (p_actor,'treasury.held_cash_credited','held_cash_credit',CAST(v_result AS CHAR),
                                            JSON_OBJECT('operation_uuid',p_uuid,'assignment_uuid',v_assignment,'subscriber_id',CAST(v_subscriber AS SIGNED),
                                                'approved_by',CAST(p_actor AS SIGNED),'amount',CAST(CAST(p_minor / 100 AS DECIMAL(14,2)) AS CHAR),
                                                'effective_on',CAST(p_day AS CHAR),'reference',p_reference,'evidence',p_evidence,
                                                'amount_minor',p_minor,'cash_movement',JSON_EXTRACT('false','$')),
                                            'internal',p_recorded,p_recorded,p_recorded);
                                    SELECT e.source_hash INTO assignment_hash FROM financial_posting_events e
                                        WHERE BINARY e.operation_uuid=BINARY v_assignment AND e.scope_key='water'
                                        AND e.source_type='held_cash_assignment' AND e.leg='identified_liability'
                                        AND BINARY e.source_id=BINARY v_assignment AND e.amount_minor=v_assigned FOR UPDATE;
                                    IF assignment_hash IS NULL THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held credit assignment registry missing';
                                    END IF;
                                    CALL financial_apply_source_ledger('held_cash_credit',v_result,
                                        'تسوية فائض نقدي محتجز لصالح المشترك',p_recorded,p_period);
                                    CALL financial_refresh_subscriber_balance(v_subscriber,p_period);
                                    CALL financial_derive_receipt_allocation(v_subscriber,credit_allocation);
                                    SELECT allocation_hash INTO credit_prior_hash FROM payment_allocation_revisions
                                        WHERE subscriber_id=v_subscriber ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                                    IF credit_prior_hash IS NULL OR BINARY credit_prior_hash<>BINARY SHA2(credit_allocation,256) THEN
                                        CALL financial_persist_allocation_snapshot(v_subscriber,p_period,credit_allocation,p_recorded,TRUE);
                                    END IF;
                                    SET credit_invoice=0;
                                    credit_invoice_loop: LOOP
                                        SELECT MIN(id) INTO credit_next_invoice FROM invoices WHERE subscriber_id=v_subscriber
                                            AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') AND id>credit_invoice;
                                        IF credit_next_invoice IS NULL THEN LEAVE credit_invoice_loop; END IF;
                                        SET credit_invoice=credit_next_invoice;
                                        CALL financial_apply_invoice_projection(p_period,credit_invoice,'allocation',NULL,NULL,p_day,p_recorded);
                                        CALL financial_apply_invoice_projection(p_period,credit_invoice,'status',NULL,NULL,p_day,p_recorded);
                                    END LOOP;
                                    SELECT id INTO credit_ledger FROM transactions WHERE HEX(reference_type)='__CREDIT_TYPE__'
                                        AND reference_id=v_result AND type='held_cash_credit' AND deleted_at IS NULL FOR UPDATE;
                                    IF credit_ledger IS NULL THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held credit subscriber posting missing';
                                    END IF;
                                    SET credit_ledger_hash=SHA2(CONCAT('{"format":1,"transaction_id":"',credit_ledger,
                                        '","subscriber_id":"',v_subscriber,'","original_meter_id":null,"posting_type":"held_cash_credit","reference_type":',
                                        JSON_QUOTE(CONVERT(UNHEX('__CREDIT_TYPE__') USING utf8mb4)),
                                        ',"reference_id":"',v_result,'","amount_minor":"',p_minor,'","currency":"YER"}'),256);
                                    SET credit_source_hash=SHA2(CONCAT('{"format":1,"uuid":"',p_uuid,'","assignment_uuid":"',v_assignment,
                                        '","assignment_hash":"',assignment_hash,'","credit_id":"',v_result,'","subscriber_id":"',v_subscriber,
                                        '","approved_by":"',p_actor,'","amount_minor":"',p_minor,'","effective_on":"',p_day,
                                        '","reference":',JSON_QUOTE(p_reference),',"evidence":',JSON_QUOTE(p_evidence),
                                        ',"ledger_hash":"',credit_ledger_hash,'"}'),256);
                                    SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',p_uuid,'","scope":"water","period_id":',p_period,
                                        ',"effective_on":"',p_day,'","epoch":',authority_epoch,',"version":',authority_version,
                                        ',"legs":[{"source_type":"held_cash_credit","source_id":"',v_result,
                                        '","leg":"identified_liability","amount_minor":"',-p_minor,'","currency":"YER","source_hash":"',credit_source_hash,
                                        '"},{"source_type":"ledger_transaction","source_id":"',credit_ledger,
                                        '","leg":"subscriber","amount_minor":"',p_minor,'","currency":"YER","source_hash":"',credit_ledger_hash,'"}]}');
                                    CALL financial_record_operation(p_uuid,'water',p_period,p_day,authority_epoch,authority_version,
                                        DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(registry_bytes,256),registry_bytes);
                                END IF;
                            END IF;
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_held_cash;
                    SELECT v_result AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace(['__USER_TYPE__','__SOURCE_WATERMARK__','__CREDIT_TYPE__'],[strtoupper(bin2hex(User::class)),CashRefundPermitIssuer::watermarkSql(),strtoupper(bin2hex(\App\Models\TreasuryHeldCashCredit::class))],$sql));
    }

    public static function activationPayload(array $row, array $proof): string
    {
        return json_encode([$row['proposal_uuid'],$row['operation_uuid'],$row['credit_id'],$row['treasury_account_id'],
            $row['revision_id'],$row['allocation_hash'],$row['amount_minor'],$row['applied_minor'],
            $proof['recorded_balance_minor'],$proof['pending_refunds_minor'],$proof['protected_minor'],
            $row['effective_on'],$row['evidence']], JSON_THROW_ON_ERROR);
    }

    public function activateRelease(array $row, array $proof, ?string $permit): int
    {
        if (! is_string($permit) || ! preg_match('/\A[0-9a-f]{64}\z/', $permit)) {
            throw new \DomainException('held_release_independent_verification_required');
        }
        $payload = self::activationPayload($row,$proof);
        try {
            $id = $this->call('release_activate',$row['operation_uuid'],$row['actor_id'],$row['credit_id'],
                assignment:$row['proposal_uuid'],other:$row['treasury_account_id'],
                evidence:json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR),date:$row['effective_on']);
            if ($id===null || $id<=0) throw new \DomainException('held_cash_routine_result_missing');
            $this->verify('held_cash_release_journal',$row,$id);
            return $id;
        } catch (\Throwable) {
            throw new \DomainException('held_release_activation_permit_rejected');
        }
    }

    public static function releaseDocumentAuthority(string $kind,array $row,int $actor,int $account,int $credit,
        ?string $permit,?int $verifier): string
    {
        $context=FinancialWriteGate::currentContext();
        $operation='held_'.$kind;
        $payload=CashRefundPermitIssuer::payload(['operation'=>$operation,'scope'=>'water','currency'=>'YER',
            'actor_id'=>$actor,'credit_id'=>$credit,'account_id'=>$account,'period_id'=>$context['period_id'],
            'period_version'=>$context['version'],'fence_epoch'=>$context['epoch'],'effective_on'=>$context['effective_on'],
            'document'=>$row]);
        if ($verifier!==null) return app(RefundSourcePermitIssuer::class)->issueLocked($verifier,$actor,$context['period_id'],$payload,$operation);
        if (!is_string($permit) || !preg_match('/\A[0-9a-f]{64}\z/',$permit)) {
            throw new \DomainException('held_release_document_independent_permit_required');
        }
        return json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR);
    }

    public function shadowReleaseDecision(array $row,string $authority): int
    {
        if ($row['kind'] !== 'release' || ! is_string($row['proposal_uuid'])) {
            throw new \DomainException('held_release_journal_kind');
        }
        $id = $this->call('release_decide', $row['operation_uuid'], $row['actor_id'], $row['credit_id'],
            assignment: $row['proposal_uuid'], other: $row['treasury_account_id'], evidence: $authority,
            date: $row['effective_on']);
        if ($id === null || $id<=0) throw new \DomainException('held_cash_routine_result_missing');
        $this->verify('held_cash_release_journal', $row, $id);
        return $id;
    }

    public function releaseProposal(array $row,string $authority): void
    {
        $this->call('release_propose', $row['operation_uuid'], $row['proposed_by'], $row['credit_id'],
            other: $row['treasury_account_id'], minor: $row['amount_minor'], reference: $row['reference'],
            evidence: $authority, date: $row['effective_on']);
        $this->verify('held_cash_release_proposals', $row);
    }

    public function releaseWithdrawal(array $row, int $accountId, int $creditId,string $authority): void
    {
        $this->call('release_withdraw', $row['proposal_uuid'], $row['withdrawn_by'], $creditId,
            other: $accountId, evidence: $authority, date: $row['effective_on']);
        $actual = DB::table('held_cash_release_withdrawals')->where('proposal_uuid', $row['proposal_uuid'])->lockForUpdate()->sole();
        foreach ($row as $key => $value) {
            if ((string) $actual->$key !== (string) $value) throw new \DomainException('held_cash_routine_result_mismatch');
        }
    }

    public function recognize(array $record): int
    {
        $id = $this->call('recognize', $record['operation_uuid'], target: $record['treasury_cash_adjustment_id']);
        return (int) $this->verify('treasury_held_cash_liabilities', $record, $id)->id;
    }

    public function assign(array $row,?string $permit=null,?string $payload=null): void
    {
        $envelope=$this->authorityEnvelope($permit,$payload);
        try {
            $this->call('assign',$row['operation_uuid'],$row['approved_by'],$row['liability_id'],
                other:$row['subscriber_id'],minor:$row['amount_minor'],reference:$row['reference'],evidence:$envelope,date:$row['effective_on']);
        } catch (\Throwable $error) {
            throw new \DomainException('held_authority_permit_rejected',0,$error);
        }
        $this->verify('treasury_held_cash_assignments',$row);
        $operation=DB::table('financial_posting_operations')->where('operation_uuid',$row['operation_uuid'])->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite(FinancialWriteGate::currentContext(),$row['operation_uuid'],$operation->payload_hash,2);
    }

    public function authorize(array $row,\DateTimeImmutable $now,?string $permit=null,?string $payload=null): void
    {
        $envelope=$this->authorityEnvelope($permit,$payload);
        try {
            $this->call('authorize',$row['operation_uuid'],$row['authorized_by'],assignment:$row['assignment_uuid'],
                other:$row['executor_id'],minor:$row['amount_minor'],reference:$row['reference'],evidence:$envelope,
                date:$row['effective_on'],now:$now,stamp:$row['authorized_at_utc']);
        } catch (\Throwable $error) {
            throw new \DomainException('held_authority_permit_rejected',0,$error);
        }
        $this->verify('treasury_held_cash_payout_authorizations',$row);
    }

    public function cancel(array $row,?string $permit=null,?string $payload=null): void
    {
        $envelope=$this->authorityEnvelope($permit,$payload);
        try {
            $this->call('cancel',$row['operation_uuid'],$row['cancelled_by'],evidence:$envelope,date:$row['effective_on']);
        } catch (\Throwable $error) {
            throw new \DomainException('held_authority_permit_rejected',0,$error);
        }
        $this->verify('treasury_held_cash_payout_cancellations',$row);
    }

    private function authorityEnvelope(?string $permit,?string $payload): string
    {
        if (! is_string($permit)||preg_match('/\A[0-9a-f]{64}\z/',$permit)!==1||!is_string($payload)) {
            throw new \DomainException('held_independent_permit_required');
        }
        return json_encode(['permit'=>$permit,'payload'=>$payload],JSON_THROW_ON_ERROR);
    }

    public function payout(array $row,int $account,\DateTimeImmutable $now,?string $permit=null,?string $payload=null): void
    {
        $envelope=$this->authorityEnvelope($permit,$payload);
        try {
            $this->call('payout',$row['operation_uuid'],$row['approved_by'],assignment:$row['assignment_uuid'],
                minor:$row['amount_minor'],reference:$row['reference'],evidence:$envelope,date:$row['effective_on'],now:$now,
                stamp:$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'));
        } catch (\Throwable $error) {
            throw new \DomainException('held_authority_permit_rejected',0,$error);
        }
        $operation=DB::table('financial_posting_operations')->where('operation_uuid',$row['operation_uuid'])->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite(FinancialWriteGate::currentContext(),$row['operation_uuid'],$operation->payload_hash,2);
        $this->verify('treasury_held_cash_payouts', $row);
        $posting = DB::table('treasury_postings')->where('held_cash_payout_uuid', $row['operation_uuid'])->sole();
        if ((int) $posting->treasury_account_id !== $account || (int) $posting->amount_minor !== -$row['amount_minor']) {
            throw new \DomainException('held_cash_routine_result_mismatch');
        }
    }

    public function credit(array $row,int $minor,?string $permit=null,?string $payload=null): object
    {
        $envelope=$this->authorityEnvelope($permit,$payload);
        $revisionBefore=(int)DB::table('payment_allocation_revisions')->max('id');
        try {
            $id=$this->call('credit',$row['operation_uuid'],$row['approved_by'],assignment:$row['assignment_uuid'],
                other:$row['subscriber_id'],minor:$minor,reference:$row['reference'],evidence:$envelope,date:$row['effective_on']);
        } catch (\Throwable $error) {
            throw new \DomainException('held_authority_permit_rejected',0,$error);
        }
        $operation=DB::table('financial_posting_operations')->where('operation_uuid',$row['operation_uuid'])->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite(FinancialWriteGate::currentContext(),$row['operation_uuid'],$operation->payload_hash,2);
        foreach (DB::table('payment_allocation_revisions')->where('id','>',$revisionBefore)->orderBy('id')->lockForUpdate()->get() as $revision) {
            FinancialWriteGate::recordAllocationRevision((int)$revision->id);
        }
        return $this->verify('treasury_held_cash_credits',$row,$id);
    }

    private function call(string $kind, string $uuid, ?int $actor = null, ?int $target = null, ?string $assignment = null,
        ?int $other = null, ?int $minor = null, ?string $reference = null, ?string $evidence = null,
        ?string $date = null, ?\DateTimeImmutable $now = null, ?string $stamp = null): ?int
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if ($date !== null && $date !== $context['effective_on']) throw new \DomainException('held_cash_routine_date_mismatch');
        $recorded = $now === null ? now()->utc()->format('Y-m-d H:i:s') : $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',',array_fill(0,13,'?')).')');
        try {
            $statement->execute([$context['period_id'],$kind,$actor,$target,$assignment,$uuid,$other,$minor,
                $reference,$evidence,$context['effective_on'],$recorded,$stamp]);
            $result=null;
            do {
                if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (array_key_exists('id',$row)) $result=$row;
                }
            } while ($statement->nextRowset());
            if ($result===null) throw new \DomainException('held_cash_routine_result_missing');
            return $result['id']===null?null:(int)$result['id'];
        } catch (\PDOException $error) {
            if (in_array($kind,['release_propose','release_withdraw','release_decide'],true)) {
                throw new \DomainException('held_release_document_permit_rejected',0,$error);
            }
            throw $error;
        } finally {
            $statement->closeCursor();
        }
    }

    private function verify(string $table, array $record, ?int $id = null): object
    {
        $row = DB::table($table)->where('operation_uuid',$record['operation_uuid'])->lockForUpdate()->sole();
        if ($id !== null && (int) $row->id !== $id) throw new \DomainException('held_cash_routine_result_mismatch');
        foreach ($record as $key => $value) {
            if ((string) $row->$key !== (string) $value) throw new \DomainException('held_cash_routine_result_mismatch');
        }
        return $row;
    }
}
