<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashHandover;
use App\Models\CashSession;
use App\Models\User;
use App\Support\CashCustodyAmounts as Cash;
use App\Support\DecimalDomain;
use Illuminate\Support\Facades\DB;

/** Restricted source creation for treasury openings and physical custody.
 * Dispatch/receipt append their matching treasury effect atomically. The
 * parent writer continues to prove reservations, independent evidence,
 * audit, replay and registry membership. Raw EXECUTE is not authorization. */
final class FinancialTreasuryCustodyRoutine
{
    public const NAME = 'financial_record_treasury_custody';

    public function install(): void
    {
        if (! app()->environment(['testing','staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Treasury custody routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_kind VARCHAR(16), IN p_actor BIGINT UNSIGNED,
             IN p_first BIGINT UNSIGNED, IN p_second BIGINT UNSIGNED, IN p_minor BIGINT,
             IN p_code VARCHAR(50), IN p_name VARCHAR(150), IN p_channel VARCHAR(16),
             IN p_reference VARCHAR(150), IN p_evidence TEXT, IN p_day DATE, IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuance_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE doc_id BIGINT UNSIGNED;
                DECLARE posting_id BIGINT UNSIGNED;
                DECLARE custody_first_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE custody_second_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE from_value BIGINT UNSIGNED;
                DECLARE to_value BIGINT UNSIGNED;
                DECLARE actor_value BIGINT UNSIGNED;
                DECLARE date_value DATE;
                DECLARE amount_value BIGINT;
                DECLARE reference_value VARCHAR(150);
                DECLARE counted_value DECIMAL(14,2);
                DECLARE expected_value DECIMAL(14,2);
                DECLARE variance_value DECIMAL(14,2);
                DECLARE prior_value DECIMAL(65,0);
                DECLARE admin_value BOOLEAN DEFAULT FALSE;
                SAVEPOINT water_treasury_custody;
                ROLLBACK TO SAVEPOINT water_treasury_custody;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_treasury_custody;
                        RELEASE SAVEPOINT water_treasury_custody;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor > 0 AND p_recorded IS NOT NULL AND p_day IS NOT NULL
                        AND p_day <= DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND p_minor BETWEEN 0 AND 99999999999999
                        AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150
                        AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 10 AND 2000
                        AND BINARY p_kind IN (BINARY 'open', BINARY 'dispatch', BINARY 'receive', BINARY 'handover'),0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury custody request invalid';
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
                    SET admin_value = EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                        WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                        AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web');
                    IF scope_value IS NULL OR period_value IS NULL OR issuance_value IS NULL OR NOT admin_value
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY opening_reference = BINARY p_reference FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_postings WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_transfers WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_transfer_receipts WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM cash_handovers WHERE BINARY reference = BINARY p_reference FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payment_refunds WHERE BINARY disbursement_reference = BINARY p_reference FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY evidence_reference = BINARY p_reference FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury custody authority or reference invalid';
                    END IF;
                    IF BINARY p_kind = BINARY 'open' THEN
                        IF p_first IS NOT NULL OR p_second IS NOT NULL OR NOT COALESCE(
                            REGEXP_LIKE(p_code, '^[A-Z0-9_-]{2,50}$','c') AND CHAR_LENGTH(TRIM(p_name)) BETWEEN 2 AND 150
                            AND BINARY p_channel IN (BINARY 'cash',BINARY 'bank'),0)
                            OR EXISTS (SELECT 1 FROM treasury_accounts WHERE BINARY code = BINARY p_code FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury opening invalid';
                        END IF;
                        INSERT INTO treasury_accounts (code,name,channel,opening_on,opening_minor,opening_reference,
                            opening_evidence,opened_by,created_at,updated_at)
                        VALUES (p_code,p_name,p_channel,p_day,p_minor,p_reference,p_evidence,p_actor,p_recorded,p_recorded);
                        SET doc_id = LAST_INSERT_ID();
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'treasury.opened','treasury_account',CAST(doc_id AS CHAR),
                            JSON_OBJECT('code',p_code,'name',p_name,'channel',p_channel,'opening_on',CAST(p_day AS CHAR),
                                'opening_minor',p_minor,'opening_reference',p_reference,'opening_evidence',p_evidence,'opened_by',p_actor),
                            'internal',p_recorded,p_recorded,p_recorded);
                    ELSE
                        IF p_code IS NOT NULL OR p_name IS NOT NULL OR p_channel IS NOT NULL OR p_minor <= 0 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury movement invalid';
                        END IF;
                        IF BINARY p_kind = BINARY 'dispatch' THEN
                            IF NOT COALESCE(p_first > 0 AND p_second > 0 AND p_first <> p_second,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury transfer accounts invalid';
                            END IF;
                            SELECT id INTO custody_first_id FROM treasury_accounts WHERE id = LEAST(p_first,p_second)
                                AND opening_on <= p_day FOR UPDATE;
                            SELECT id INTO custody_second_id FROM treasury_accounts WHERE id = GREATEST(p_first,p_second)
                                AND opening_on <= p_day FOR UPDATE;
                            IF custody_first_id IS NULL OR custody_second_id IS NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury transfer accounts invalid';
                            END IF;
                            INSERT INTO treasury_transfers (from_account_id,to_account_id,amount_minor,reference,
                                dispatched_on,evidence,dispatched_by,created_at,updated_at)
                            VALUES (p_first,p_second,p_minor,p_reference,p_day,p_evidence,p_actor,p_recorded,p_recorded);
                            SET doc_id = LAST_INSERT_ID();
                            INSERT INTO treasury_postings (treasury_account_id,treasury_transfer_id,kind,amount_minor,
                                effective_on,evidence_reference,posted_by,created_at,updated_at)
                            VALUES (p_first,doc_id,'internal_transfer_out',-p_minor,p_day,p_reference,p_actor,p_recorded,p_recorded);
                            SET posting_id = LAST_INSERT_ID();
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'treasury.transfer_dispatched','treasury_transfer',CAST(doc_id AS CHAR),
                                JSON_OBJECT('from_account_id',p_first,'to_account_id',p_second,'amount_minor',p_minor,
                                    'reference',p_reference,'dispatched_on',CAST(p_day AS CHAR),'evidence',p_evidence,
                                    'dispatched_by',p_actor,'posting_id',posting_id,'in_transit_minor',p_minor),
                                'internal',p_recorded,p_recorded,p_recorded);
                        ELSEIF BINARY p_kind = BINARY 'receive' THEN
                            SELECT id,from_account_id,to_account_id,dispatched_by,dispatched_on,amount_minor,reference
                                INTO custody_first_id,from_value,to_value,actor_value,date_value,amount_value,reference_value
                                FROM treasury_transfers WHERE id = p_first FOR UPDATE;
                            IF custody_first_id IS NULL OR p_second IS NOT NULL OR actor_value = p_actor OR p_day < date_value
                                OR p_minor <> amount_value OR EXISTS (SELECT 1 FROM treasury_transfer_receipts
                                    WHERE treasury_transfer_id = p_first FOR UPDATE)
                                OR NOT EXISTS (SELECT 1 FROM treasury_accounts WHERE id = to_value AND opening_on <= p_day FOR UPDATE)
                                OR NOT EXISTS (SELECT 1 FROM treasury_postings t JOIN financial_posting_events e
                                    ON e.source_type = 'treasury_posting' AND e.scope_key = 'water' AND e.leg = 'treasury'
                                    AND BINARY e.source_id = BINARY CAST(t.id AS CHAR) AND e.amount_minor = -amount_value
                                    WHERE t.treasury_transfer_id = p_first AND t.kind = 'internal_transfer_out'
                                    AND t.treasury_account_id = from_value AND t.amount_minor = -amount_value
                                    AND t.effective_on = date_value AND t.posted_by = actor_value
                                    AND BINARY t.evidence_reference = BINARY reference_value FOR UPDATE) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury transfer receipt invalid';
                            END IF;
                            INSERT INTO treasury_transfer_receipts (treasury_transfer_id,amount_minor,reference,received_on,
                                evidence,received_by,created_at,updated_at)
                            VALUES (p_first,p_minor,p_reference,p_day,p_evidence,p_actor,p_recorded,p_recorded);
                            SET doc_id = LAST_INSERT_ID();
                            INSERT INTO treasury_postings (treasury_account_id,treasury_transfer_receipt_id,kind,
                                amount_minor,effective_on,evidence_reference,posted_by,created_at,updated_at)
                            VALUES (to_value,doc_id,'internal_transfer_in',p_minor,p_day,p_reference,p_actor,p_recorded,p_recorded);
                            SET posting_id = LAST_INSERT_ID();
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'treasury.transfer_received','treasury_transfer_receipt',CAST(doc_id AS CHAR),
                                JSON_OBJECT('treasury_transfer_id',p_first,'amount_minor',p_minor,'reference',p_reference,
                                    'received_on',CAST(p_day AS CHAR),'evidence',p_evidence,'received_by',p_actor,
                                    'posting_id',posting_id,'in_transit_minor',0),
                                'internal',p_recorded,p_recorded,p_recorded);
                        ELSE
                            SELECT id,user_id,DATE(closed_at),counted_amount,expected_amount,variance_amount
                                INTO custody_first_id,actor_value,date_value,counted_value,expected_value,variance_value
                                FROM cash_sessions WHERE id = p_first AND state = 'approved' AND settlement_basis = 'physical_cash'
                                AND closed_at IS NOT NULL AND approved_at IS NOT NULL AND approved_by <> user_id FOR UPDATE;
                            SELECT COALESCE(SUM(amount * 100),0) INTO prior_value FROM cash_handovers WHERE cash_session_id = p_first FOR UPDATE;
                            IF custody_first_id IS NULL OR p_second IS NOT NULL OR actor_value = p_actor OR p_day < date_value
                                OR NOT COALESCE(counted_value >= 0 AND expected_value >= 0
                                    AND variance_value = counted_value - expected_value AND prior_value >= 0
                                    AND p_minor <= counted_value * 100 - prior_value,0)
                                OR (variance_value > 0 AND (prior_value <> 0 OR p_minor <> counted_value * 100)) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Treasury handover capacity invalid';
                            END IF;
                            INSERT INTO cash_handovers (cash_session_id,received_by,amount,reference,received_on,evidence,created_at,updated_at)
                            VALUES (p_first,p_actor,p_minor / 100.00,p_reference,p_day,p_evidence,p_recorded,p_recorded);
                            SET doc_id = LAST_INSERT_ID();
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'cash_handover.received',CONVERT(UNHEX('__HANDOVER_TYPE__') USING utf8mb4),CAST(doc_id AS CHAR),
                                JSON_OBJECT('received_minor',CAST(prior_value AS SIGNED)),
                                JSON_OBJECT('id',doc_id,'cash_session_id',p_first,'received_by',p_actor,
                                    'amount',CAST(CAST(p_minor / 100 AS DECIMAL(14,2)) AS CHAR),'reference',p_reference,
                                    'received_on',CONCAT(CAST(p_day AS CHAR),'T00:00:00.000000Z'),'evidence',p_evidence,
                                    'created_at',DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),
                                    'updated_at',DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),
                                    'received_minor',CAST(prior_value+p_minor AS SIGNED),'target_minor',CAST(counted_value*100 AS SIGNED),
                                    'subscriber_receipt_created',JSON_EXTRACT('false','$')),
                                'internal',p_recorded,p_recorded,p_recorded);
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_treasury_custody;
                    SELECT doc_id AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, [
            '__USER_TYPE__' => strtoupper(bin2hex(User::class)),
            '__HANDOVER_TYPE__' => strtoupper(bin2hex(CashHandover::class)),
        ]));
    }

    public function opening(array $record, User $actor, GatedTreasuryOpeningFundingWriter $writer): int
    {
        if (! $writer->allowsOpening($record['code'], (int) $actor->id)) throw new \DomainException('gated_treasury_opening_writer_required');
        $id = $this->call('open', (int) $actor->id, null, null, $record['opening_minor'], $record['code'], $record['name'],
            $record['channel'], $record['opening_reference'], $record['opening_evidence'], $record['opening_on']);
        $this->verify('treasury_accounts', $id, $record);
        return $id;
    }

    public function transfer(string $kind, array $record, User $actor, GatedTreasuryTransferWriter $writer): array
    {
        $dispatch = $kind === 'dispatch';
        if (! $writer->allowsMutation($kind, $dispatch ? $record['reference'] : (string) $record['treasury_transfer_id'], (int) $actor->id)) {
            throw new \DomainException('gated_treasury_transfer_writer_required');
        }
        $id = $this->call($kind, (int) $actor->id, $dispatch ? $record['from_account_id'] : $record['treasury_transfer_id'],
            $dispatch ? $record['to_account_id'] : null, $record['amount_minor'], null, null, null,
            $record['reference'], $record['evidence'], $record[$dispatch ? 'dispatched_on' : 'received_on']);
        $this->verify($dispatch ? 'treasury_transfers' : 'treasury_transfer_receipts', $id, $record);
        $posting = DB::table('treasury_postings')->where($dispatch ? 'treasury_transfer_id' : 'treasury_transfer_receipt_id', $id)->lockForUpdate()->sole();
        return [$id, (int) $posting->id];
    }

    public function handover(CashSession $session, User $actor, int $minor, string $reference, string $date,
        string $evidence, GatedCashHandoverWriter $writer): CashHandover
    {
        if (! $writer->allowsRecord((int) $session->id, $reference, (int) $actor->id)) throw new \DomainException('gated_handover_writer_required');
        $id = $this->call('handover', (int) $actor->id, (int) $session->id, null, $minor, null, null, null, $reference, $evidence, $date);
        $this->verify('cash_handovers', $id, ['cash_session_id' => $session->id, 'received_by' => $actor->id,
            'amount' => Cash::sessionDecimal($minor), 'reference' => $reference, 'received_on' => $date, 'evidence' => $evidence]);
        return CashHandover::query()->findOrFail($id);
    }

    private function call(string $kind, int $actor, ?int $first, ?int $second, int $minor,
        ?string $code, ?string $name, ?string $channel, string $reference, string $evidence, string $date): int
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if ($context['effective_on'] !== $date) throw new \DomainException('treasury_custody_date_mismatch');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'('.implode(',', array_fill(0, 13, '?')).')');
        try {
            $statement->execute([$context['period_id'], $kind, $actor, $first, $second, $minor, $code, $name, $channel,
                $reference, $evidence, $date, now()->utc()->format('Y-m-d H:i:s')]);
            return (int) $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
    }

    private function verify(string $table, int $id, array $record): void
    {
        $row = DB::table($table)->where('id',$id)->lockForUpdate()->sole();
        foreach ($record as $key => $value) {
            if ((string) $row->$key !== (string) $value) throw new \DomainException('treasury_custody_result_mismatch');
        }
    }
}
