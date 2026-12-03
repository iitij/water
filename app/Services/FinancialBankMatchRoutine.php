<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Separate manual permit-backed match and source-derived automatic match.
 * Automatic matches are not independent business authority: the parent fee
 * and collection operations still need their own strict operation boundary. */
final class FinancialBankMatchRoutine
{
    public const MANUAL = 'financial_match_authorized_bank_line';
    public const AUTOMATIC = 'financial_match_bank_source';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Bank match routine requires candidate MySQL.');
        }
        $common = "
            DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
            DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
            DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
            DECLARE match_id BIGINT UNSIGNED DEFAULT NULL;
            DECLARE statement_id_value BIGINT UNSIGNED DEFAULT NULL;
            DECLARE imported_by_value BIGINT UNSIGNED;
            DECLARE account_value BIGINT UNSIGNED;
            DECLARE line_amount DECIMAL(65,0);
            DECLARE posting_amount DECIMAL(65,0);
            DECLARE from_value DATE;
            DECLARE to_value DATE;
            DECLARE booked_value DATE;
            DECLARE posted_value DATE;
            DECLARE posting_account BIGINT UNSIGNED DEFAULT NULL;
            DECLARE posting_kind VARCHAR(64);
            DECLARE fee_id BIGINT UNSIGNED;
            DECLARE collection_id BIGINT UNSIGNED;
            DECLARE actor_value BIGINT UNSIGNED DEFAULT NULL;
            DECLARE evidence_value TEXT;
            DECLARE line_value BIGINT UNSIGNED;
            DECLARE posting_value BIGINT UNSIGNED;
            DECLARE audit_time DATETIME;
            ";
        $lock = "
            SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water'
                AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
            SELECT id INTO locked_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                AND state = 'OPEN' AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
            SELECT id INTO issuance_id FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
            SELECT treasury_account_id, amount_minor, effective_on, kind, treasury_bank_fee_id, treasury_bank_collection_id
                INTO posting_account, posting_amount, posted_value, posting_kind, fee_id, collection_id
                FROM treasury_postings WHERE id = posting_value FOR UPDATE;
            SELECT b.id, b.imported_by, b.treasury_account_id, l.amount_minor, b.from_date, b.to_date, l.booked_on
                INTO statement_id_value, imported_by_value, account_value, line_amount, from_value, to_value, booked_value
                FROM bank_statement_lines l JOIN bank_statements b ON b.id = l.bank_statement_id
                JOIN treasury_accounts a ON a.id = b.treasury_account_id AND a.channel = 'bank'
                WHERE l.id = line_value AND l.treasury_account_id = b.treasury_account_id FOR UPDATE;
            IF locked_scope IS NULL OR locked_period IS NULL OR issuance_id IS NULL
                OR statement_id_value IS NULL OR posting_account IS NULL OR account_value <> posting_account
                OR line_amount = 0 OR line_amount <> posting_amount
                OR booked_value < from_value OR booked_value > to_value
                OR posted_value < from_value OR posted_value > to_value THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank match destination invalid';
            END IF;";
        $insert = "
            IF actor_value IS NULL OR actor_value = imported_by_value
                OR evidence_value IS NULL OR CHAR_LENGTH(TRIM(evidence_value)) NOT BETWEEN 10 AND 2000
                OR NOT EXISTS (SELECT 1 FROM users WHERE id = actor_value AND disabled_at IS NULL FOR UPDATE)
                OR EXISTS (SELECT 1 FROM bank_statement_matches m WHERE m.bank_statement_line_id = line_value
                    OR m.treasury_posting_id = posting_value FOR UPDATE) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank match actor or evidence invalid';
            END IF;
            SET audit_time = UTC_TIMESTAMP();
            INSERT INTO bank_statement_matches (bank_statement_line_id, treasury_posting_id, matched_by, evidence, created_at, updated_at)
                VALUES (line_value, posting_value, actor_value, evidence_value, audit_time, audit_time);
            SET match_id = LAST_INSERT_ID();";
        $start = "SAVEPOINT water_bank_match; ROLLBACK TO SAVEPOINT water_bank_match;
            BEGIN DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK TO SAVEPOINT water_bank_match;
                RELEASE SAVEPOINT water_bank_match; RESIGNAL; END;";
        $end = "RELEASE SAVEPOINT water_bank_match; SELECT match_id AS id; END; END";
        DB::unprepared('CREATE PROCEDURE '.self::MANUAL."(IN p_ticket CHAR(64), IN p_actor BIGINT UNSIGNED,
            IN p_period BIGINT UNSIGNED, IN p_payload LONGTEXT) MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
            {$common}
            {$start}
            IF NOT COALESCE(JSON_VALID(p_payload), 0) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank match payload invalid';
            END IF;
            CALL financial_consume_operation_permit(p_ticket, 'bank_statement_match', p_actor, p_period, SHA2(p_payload, 256));
            IF NOT COALESCE(JSON_TYPE(p_payload) = 'ARRAY' AND JSON_LENGTH(p_payload) = 4
                AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[0]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[1]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[2]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[3]')) = 'STRING', 0) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank match payload invalid';
            END IF;
            SET line_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[1]'));
            SET posting_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[2]'));
            SET actor_value = p_actor;
            SET evidence_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[3]'));
            {$lock}
            IF statement_id_value <> CAST(JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[0]')) AS UNSIGNED)
                OR posting_kind IN ('bank_fee', 'bank_collection') OR fee_id IS NOT NULL OR collection_id IS NOT NULL
                OR NOT EXISTS (SELECT 1 FROM financial_periods p WHERE p.id = p_period
                    AND to_value >= p.start_on AND to_value < p.next_on FOR UPDATE)
                OR NOT EXISTS (SELECT 1 FROM financial_posting_events e WHERE e.scope_key = 'water'
                    AND e.source_type = 'treasury_posting' AND BINARY e.source_id = BINARY CAST(posting_value AS CHAR)
                    AND e.leg = 'treasury' AND e.amount_minor = posting_amount FOR UPDATE) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank match manual source invalid';
            END IF;
            {$insert}
            INSERT INTO audit_events (actor_user_id, event, entity_type, entity_id, \x60after\x60, source, occurred_at, created_at, updated_at)
                VALUES (actor_value, 'bank_statement.matched', 'bank_statement_match', CAST(match_id AS CHAR),
                    JSON_OBJECT('bank_statement_line_id', line_value, 'treasury_posting_id', posting_value,
                        'matched_by', actor_value, 'evidence', evidence_value), 'internal', audit_time, audit_time, audit_time);
            {$end}");
        DB::unprepared('CREATE PROCEDURE '.self::AUTOMATIC."(IN p_period BIGINT UNSIGNED, IN p_line BIGINT UNSIGNED,
            IN p_posting BIGINT UNSIGNED) MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
            {$common}
            {$start}
            SET line_value = p_line; SET posting_value = p_posting;
            {$lock}
            IF posting_kind = 'bank_fee' AND fee_id IS NOT NULL AND collection_id IS NULL THEN
                SELECT f.approved_by, f.evidence INTO actor_value, evidence_value
                    FROM treasury_bank_fees f JOIN treasury_postings p ON p.id = posting_value
                    WHERE f.id = fee_id AND f.bank_statement_line_id = line_value AND f.treasury_account_id = account_value
                    AND -f.amount_minor = line_amount AND f.charged_on = booked_value AND p.effective_on = booked_value
                    AND p.posted_by = f.approved_by AND p.evidence_reference = f.reference FOR UPDATE;
            ELSEIF posting_kind = 'bank_collection' AND collection_id IS NOT NULL AND fee_id IS NULL THEN
                SELECT c.approved_by, c.evidence INTO actor_value, evidence_value
                    FROM treasury_bank_collections c JOIN treasury_postings p ON p.id = posting_value
                    WHERE c.id = collection_id AND c.bank_statement_line_id = line_value AND c.treasury_account_id = account_value
                    AND c.amount_minor = line_amount AND c.cleared_on = booked_value AND p.effective_on = booked_value
                    AND p.posted_by = c.approved_by AND p.evidence_reference = c.reference FOR UPDATE;
            END IF;
            IF NOT EXISTS (SELECT 1 FROM financial_periods p WHERE p.id = p_period
                AND booked_value >= p.start_on AND booked_value < p.next_on FOR UPDATE) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank match source period invalid';
            END IF;
            {$insert}
            {$end}");
    }

    public function automatic(int $line, int $posting, int $actor, string $evidence): int
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $id = $this->call(DB::connection(), self::AUTOMATIC, [$context['period_id'], $line, $posting]);
        $row = DB::table('bank_statement_matches')->where('id', $id)->sole();
        if ((int) $row->matched_by !== $actor || $row->evidence !== $evidence) {
            throw new \DomainException('bank_match_source_mismatch');
        }
        return $id;
    }

    public function manual(Connection $connection, string $ticket, int $actor, int $period, string $bytes): int
    {
        if ($connection->transactionLevel() !== 0) throw new \DomainException('bank_match_transaction_invalid');
        return $connection->transaction(fn () => $this->call($connection, self::MANUAL, [$ticket, $actor, $period, $bytes]));
    }

    private function call(Connection $connection, string $routine, array $args): int
    {
        $statement = $connection->getPdo()->prepare('CALL '.$routine.'('.implode(',', array_fill(0, count($args), '?')).')');
        try {
            $statement->execute($args);
            $id = (int) $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        if ($id <= 0) throw new \DomainException('bank_match_result_invalid');
        return $id;
    }
}
