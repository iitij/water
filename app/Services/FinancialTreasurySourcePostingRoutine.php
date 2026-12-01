<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashHandover;
use App\Models\PaymentRefund;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Derive treasury effects from immutable handover/refund documents.
 * Reservation, independent completed-refund evidence and registry proof
 * remain mandatory in the enclosing gated writer. */
final class FinancialTreasurySourcePostingRoutine
{
    public const NAME = 'financial_post_treasury_source';

    public function install(): void
    {
        if (! app()->environment(['testing','staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Treasury source posting routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_kind VARCHAR(20), IN p_actor BIGINT UNSIGNED,
             IN p_account BIGINT UNSIGNED, IN p_source BIGINT UNSIGNED, IN p_day DATE, IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER main: BEGIN
                DECLARE v_scope VARCHAR(64) DEFAULT NULL;
                DECLARE v_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_lock BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_account BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_channel VARCHAR(16) DEFAULT NULL;
                DECLARE v_source BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_amount BIGINT DEFAULT NULL;
                DECLARE v_reference VARCHAR(150) DEFAULT NULL;
                DECLARE v_evidence TEXT DEFAULT NULL;
                DECLARE v_method VARCHAR(24) DEFAULT NULL;
                DECLARE v_result BIGINT UNSIGNED DEFAULT NULL;
                DECLARE v_session BIGINT UNSIGNED;
                DECLARE v_approval BIGINT UNSIGNED;
                DECLARE v_reserved BIGINT;
                DECLARE v_uuid VARCHAR(36);
                SAVEPOINT water_treasury_source;
                ROLLBACK TO SAVEPOINT water_treasury_source;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_treasury_source;
                        RELEASE SAVEPOINT water_treasury_source;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor > 0 AND p_account > 0 AND p_source > 0
                        AND p_day <= DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR))
                        AND BINARY p_kind IN (BINARY 'cash_handover',BINARY 'payment_refund',BINARY 'reserve_surplus'),0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury source posting request invalid';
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
                    SELECT id INTO v_lock FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    SELECT id,channel INTO v_account,v_channel FROM treasury_accounts
                        WHERE id=p_account AND opening_on <= p_day FOR UPDATE;
                    IF v_scope IS NULL OR v_period IS NULL OR v_lock IS NULL OR v_account IS NULL
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                            WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                            AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web') THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury source posting authority invalid';
                    END IF;
                    IF BINARY p_kind=BINARY 'payment_refund' AND EXISTS (SELECT 1 FROM payment_refunds
                        WHERE id=p_source AND BINARY method=BINARY 'bank_transfer' FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank refund requires atomic operation';
                    END IF;
                    IF BINARY p_kind=BINARY 'payment_refund' AND EXISTS (SELECT 1 FROM payment_refunds
                        WHERE id=p_source AND BINARY method=BINARY 'treasury_cash' FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM payment_refunds r JOIN audit_events q
                            ON q.event='financial.completed_cash_refund_requested'
                            AND q.entity_type='completed_cash_refund_request' AND q.actor_user_id=r.recorded_by
                            AND JSON_EXTRACT(q.`after`,'$.payment_id')=r.payment_id
                            AND JSON_EXTRACT(q.`after`,'$.account_id')=p_account
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reference'))=BINARY r.disbursement_reference
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.date')) AS DATE)<=r.disbursed_on
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.reason'))=BINARY r.reason
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.evidence'))=BINARY r.evidence
                            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(q.`after`,'$.amount')) AS DECIMAL(12,2))=r.amount
                            WHERE r.id=p_source AND q.source='internal' FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ordinary cash refund requires atomic operation';
                    END IF;
                    IF BINARY p_kind = BINARY 'reserve_surplus' THEN
                        SELECT h.cash_session_id,a.id,t.id,CAST(s.variance_amount*100 AS SIGNED),o.operation_uuid
                            INTO v_session,v_approval,v_result,v_reserved,v_uuid
                            FROM cash_handovers h JOIN cash_sessions s ON s.id=h.cash_session_id
                            JOIN treasury_postings t ON t.cash_handover_id=h.id AND t.kind='cash_handover'
                            JOIN audit_events a ON a.event='cash_session.approved' AND HEX(a.entity_type)='__SESSION_TYPE__'
                                AND BINARY a.entity_id=BINARY CAST(s.id AS CHAR) AND a.actor_user_id=s.approved_by
                            JOIN audit_events r ON r.event='cash_handover.received' AND HEX(r.entity_type)='__HANDOVER_TYPE__'
                                AND BINARY r.entity_id=BINARY CAST(h.id AS CHAR) AND r.actor_user_id=p_actor
                            JOIN financial_posting_events e ON e.source_type='treasury_posting' AND e.leg='treasury'
                                AND BINARY e.source_id=BINARY CAST(t.id AS CHAR) AND e.amount_minor=t.amount_minor
                                AND e.scope_key='water' AND e.currency='YER'
                            JOIN financial_posting_operations o ON BINARY o.operation_uuid=BINARY e.operation_uuid
                                AND o.scope_key='water' AND o.period_id=p_period AND o.effective_on=p_day
                            WHERE h.id=p_source AND h.received_by=p_actor AND h.received_on=p_day
                                AND t.treasury_account_id=p_account AND t.posted_by=p_actor AND t.effective_on=p_day
                                AND BINARY t.evidence_reference=BINARY h.reference
                                AND BINARY v_channel=BINARY 'cash' AND s.state='approved' AND s.settlement_basis='physical_cash'
                                AND s.approved_by<>s.user_id AND s.user_id<>p_actor
                                AND s.variance_amount>0 AND s.counted_amount=s.expected_amount+s.variance_amount
                                AND h.amount=s.counted_amount AND t.amount_minor=h.amount*100
                                AND a.id<r.id AND a.source='internal' AND r.source='internal'
                                AND JSON_EXTRACT(r.`before`,'$.received_minor')=0
                                AND JSON_EXTRACT(r.`after`,'$.received_minor')=t.amount_minor
                                AND JSON_EXTRACT(r.`after`,'$.target_minor')=t.amount_minor
                                AND JSON_EXTRACT(r.`after`,'$.subscriber_receipt_created')=JSON_EXTRACT('false','$')
                                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.`after`,'$.variance_amount')) AS DECIMAL(14,2))=s.variance_amount
                                AND NOT EXISTS (SELECT 1 FROM cash_handovers x WHERE x.cash_session_id=s.id AND x.id<>h.id)
                                AND NOT EXISTS (SELECT 1 FROM financial_posting_events x WHERE BINARY x.operation_uuid=BINARY o.operation_uuid AND x.id<>e.id)
                                FOR UPDATE;
                        IF v_result IS NULL OR NOT COALESCE(v_reserved>0,0)
                            OR EXISTS (SELECT 1 FROM audit_events WHERE event='financial.handover_surplus_reserved'
                                AND BINARY entity_id=BINARY CAST(p_source AS CHAR) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Handover surplus evidence invalid';
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'financial.handover_surplus_reserved',CONVERT(UNHEX('__HANDOVER_TYPE__') USING utf8mb4),
                                CAST(p_source AS CHAR),JSON_OBJECT('session_id',CAST(v_session AS SIGNED),'handover_id',CAST(p_source AS SIGNED),
                                'account_id',CAST(p_account AS SIGNED),'posting_id',CAST(v_result AS SIGNED),'approval_id',CAST(v_approval AS SIGNED),
                                'operation_uuid',v_uuid,'reserved_minor',v_reserved),'internal',p_recorded,p_recorded,p_recorded);
                        SET v_result=LAST_INSERT_ID();
                        RELEASE SAVEPOINT water_treasury_source;
                        SELECT v_result AS id;
                        LEAVE main;
                    END IF;
                    IF BINARY p_kind = BINARY 'cash_handover' THEN
                        SELECT h.id,h.amount*100,h.reference,h.evidence INTO v_source,v_amount,v_reference,v_evidence
                            FROM cash_handovers h JOIN cash_sessions s ON s.id=h.cash_session_id
                            WHERE h.id=p_source AND h.received_by=p_actor AND h.received_on=p_day
                            AND s.state='approved' AND s.settlement_basis='physical_cash' AND s.approved_at IS NOT NULL
                            AND s.closed_at IS NOT NULL AND s.user_id<>p_actor AND p_day>=DATE(s.closed_at)
                            AND h.amount>0 AND h.amount<=s.counted_amount
                            AND BINARY v_channel=BINARY 'cash' FOR UPDATE;
                        IF EXISTS (SELECT 1 FROM treasury_postings WHERE cash_handover_id=p_source FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury handover already posted';
                        END IF;
                    ELSE
                        SELECT r.id,-r.amount*100,r.disbursement_reference,r.evidence,r.method
                            INTO v_source,v_amount,v_reference,v_evidence,v_method
                            FROM payment_refunds r JOIN payments p ON p.id=r.payment_id AND p.subscriber_id=r.subscriber_id
                            WHERE r.id=p_source AND r.recorded_by=p_actor AND r.disbursed_on=p_day
                            AND r.amount>0 AND r.amount<=p.amount AND p.payment_date<=p_day
                            AND ((r.method='treasury_cash' AND BINARY v_channel=BINARY 'cash')
                                OR (r.method='bank_transfer' AND BINARY v_channel=BINARY 'bank'))
                            AND EXISTS (SELECT 1 FROM transactions t WHERE t.reference_id=r.id
                                AND HEX(t.reference_type)='__REFUND_TYPE__' AND t.type='payment_refund'
                                AND t.subscriber_id=r.subscriber_id AND t.meter_id IS NULL
                                AND t.amount=-r.amount AND t.deleted_at IS NULL FOR UPDATE)
                            FOR UPDATE;
                        IF EXISTS (SELECT 1 FROM treasury_postings WHERE payment_refund_id=p_source FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury refund already posted';
                        END IF;
                    END IF;
                    IF v_source IS NULL OR NOT COALESCE(v_amount<>0
                        AND CHAR_LENGTH(TRIM(v_reference)) BETWEEN 3 AND 150
                        AND CHAR_LENGTH(TRIM(v_evidence))>=10,0)
                        OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference=BINARY v_reference FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference=BINARY v_reference FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury source posting evidence invalid';
                    END IF;
                    INSERT INTO treasury_postings (treasury_account_id,cash_handover_id,payment_refund_id,kind,
                        amount_minor,effective_on,evidence_reference,posted_by,created_at,updated_at)
                    VALUES (p_account,IF(BINARY p_kind=BINARY 'cash_handover',p_source,NULL),
                        IF(BINARY p_kind=BINARY 'payment_refund',p_source,NULL),p_kind,
                        v_amount,p_day,v_reference,p_actor,p_recorded,p_recorded);
                    SET v_result=LAST_INSERT_ID();
                    INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                    VALUES (p_actor,'treasury.posted','treasury_posting',CAST(v_result AS CHAR),
                        JSON_OBJECT('treasury_account_id',p_account,'cash_handover_id',IF(BINARY p_kind=BINARY 'cash_handover',p_source,NULL),
                            'payment_refund_id',IF(BINARY p_kind=BINARY 'payment_refund',p_source,NULL),'kind',p_kind,
                            'amount_minor',v_amount,'effective_on',CAST(p_day AS CHAR),'evidence_reference',v_reference),
                        'internal',p_recorded,p_recorded,p_recorded);
                    RELEASE SAVEPOINT water_treasury_source;
                    SELECT v_result AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace(
            ['__USER_TYPE__','__REFUND_TYPE__','__SESSION_TYPE__','__HANDOVER_TYPE__'],[strtoupper(bin2hex(User::class)),strtoupper(bin2hex(PaymentRefund::class)),strtoupper(bin2hex(\App\Models\CashSession::class)),strtoupper(bin2hex(CashHandover::class))],$sql));
    }

    public function reserveSurplus(CashHandover $handover, int $account, int $actor): \App\Models\AuditEvent
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context=FinancialWriteGate::currentContext();
        $stmt=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?,?,?,?,?,?,?)');
        try {
            $stmt->execute([$context['period_id'],'reserve_surplus',$actor,$account,$handover->id,
                $context['effective_on'],now()->utc()->format('Y-m-d H:i:s')]);
            $id=(int) $stmt->fetchColumn();
        } finally {
            $stmt->closeCursor();
        }
        return \App\Models\AuditEvent::query()->findOrFail($id);
    }

    public function post(array $record, User $actor, CashHandover|PaymentRefund $source,
        GatedCashHandoverWriter|GatedRefundWriter|null $writer): int
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context=FinancialWriteGate::currentContext();
        $account=(int) $record['treasury_account_id'];
        $allowed=$source instanceof CashHandover
            ? $writer instanceof GatedCashHandoverWriter && $writer->allowsPosting($source,$account,(int) $actor->id)
            : $writer instanceof GatedRefundWriter && $writer->allowsPosting($source,$account,(int) $actor->id);
        if (! $allowed || $context['effective_on'] !== $record['effective_on']) {
            throw new \DomainException('gated_treasury_source_posting_required');
        }
        $stmt=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?,?,?,?,?,?,?)');
        try {
            $stmt->execute([$context['period_id'],$record['kind'],$actor->id,$account,$source->id,
                $record['effective_on'],now()->utc()->format('Y-m-d H:i:s')]);
            $result=$stmt->fetch(\PDO::FETCH_ASSOC);
            if (! $result || (int) $result['id']<=0) throw new \DomainException('treasury_source_posting_result_missing');
            $id=(int) $result['id'];
        } finally {
            $stmt->closeCursor();
        }
        $row=DB::table('treasury_postings')->where('id',$id)->lockForUpdate()->sole();
        foreach ($record+['posted_by'=>$actor->id] as $key=>$value) {
            if ($value===null ? $row->$key!==null : (string) $row->$key!==(string) $value) {
                throw new \DomainException('treasury_source_posting_result_mismatch');
            }
        }
        return $id;
    }
}
