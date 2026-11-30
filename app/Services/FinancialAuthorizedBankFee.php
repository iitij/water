<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** A bank fee is one atomic operation, not a collection of writable tables.
 * The trusted issuer authenticates the reviewer and validates the canonical
 * request; the executor independently checks the source and consumes its
 * exact permit before persisting all evidence. Staging/QA only. */
final class FinancialAuthorizedBankFee
{
    public const NAME = 'financial_record_authorized_bank_fee';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Authorized fee routine requires candidate MySQL.');
        }
        // JSON_OBJECT reorders keys and inserts whitespace. The immutable
        // registry uses exact PHP canonical bytes, so generate fixed-order
        // compact JSON with escaped string values rather than JSON_OBJECT.
        $quote = static fn (string $value): string => "REPLACE(REPLACE(JSON_QUOTE(CAST({$value} AS CHAR CHARACTER SET utf8mb4)), CONVERT(0xE280A8 USING utf8mb4), CONVERT(0x5C7532303238 USING utf8mb4)), CONVERT(0xE280A9 USING utf8mb4), CONVERT(0x5C7532303239 USING utf8mb4))";
        $object = static function (array $fields): string {
            $parts = ["'{'"];
            foreach ($fields as $key => $expression) {
                if (count($parts) > 1) $parts[] = "','";
                $parts[] = "'\"{$key}\":'";
                $parts[] = $expression;
            }
            $parts[] = "'}'";
            return 'CONCAT('.implode(', ', $parts).')';
        };
        $source = $object([
            'fee_id' => $quote('fee_id_value'), 'statement_id' => $quote('statement_id_value'),
            'statement_hash' => $quote('statement_hash_value'), 'line_id' => $quote('line_id_value'),
            'bank_reference' => $quote('bank_reference_value'), 'match_id' => $quote('match_id_value'),
            'imported_by' => $quote('importer_value'), 'matched_by' => $quote('p_actor'),
            'reason' => $quote('reason_value'), 'evidence' => $quote('evidence_value'),
        ]);
        $effect = $object([
            'format' => '1', 'posting_id' => $quote('posting_id_value'), 'kind' => "'\"bank_fee\"'",
            'account_id' => $quote('account_id_value'), 'amount_minor' => $quote('debit_value'),
            'effective_on' => $quote('booked_value'), 'reference' => $quote('reference_value'),
            'actor_id' => $quote('p_actor'), 'source' => $source, 'currency' => "'\"YER\"'",
        ]);
        $opening = $object([
            'format' => '1', 'account_id' => $quote('account_id_value'), 'code' => $quote('account_code'),
            'channel' => "'\"bank\"'", 'effective_on' => $quote('account_open'),
            'amount_minor' => $quote('account_minor'), 'actor_id' => $quote('account_actor'),
            'reference' => $quote('account_reference'), 'evidence' => $quote('account_evidence'),
            'currency' => "'\"YER\"'",
        ]);
        $leg = $object([
            'source_type' => "'\"treasury_posting\"'", 'source_id' => $quote('posting_id_value'),
            'leg' => "'\"treasury\"'", 'amount_minor' => $quote('debit_value'),
            'currency' => "'\"YER\"'", 'source_hash' => $quote('source_digest'),
        ]);
        $envelope = $object([
            'format' => '1', 'operation_uuid' => $quote('uuid_value'), 'scope' => "'\"water\"'",
            'period_id' => 'p_period', 'effective_on' => $quote('booked_value'),
            'epoch' => 'epoch_value', 'version' => 'version_value',
            'legs' => "CONCAT('[', {$leg}, ']')",
        ]);
        $sql = <<<'SQL'
            (IN p_ticket CHAR(64), IN p_actor BIGINT UNSIGNED, IN p_period BIGINT UNSIGNED, IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE statement_id_value BIGINT UNSIGNED;
                DECLARE line_id_value BIGINT UNSIGNED;
                DECLARE account_id_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE importer_value BIGINT UNSIGNED;
                DECLARE statement_hash_value CHAR(64);
                DECLARE bank_reference_value VARCHAR(150);
                DECLARE debit_value BIGINT;
                DECLARE booked_value DATE;
                DECLARE from_value DATE;
                DECLARE to_value DATE;
                DECLARE account_open DATE;
                DECLARE account_code VARCHAR(150);
                DECLARE account_minor BIGINT;
                DECLARE account_actor BIGINT UNSIGNED;
                DECLARE account_reference VARCHAR(150);
                DECLARE account_evidence TEXT;
                DECLARE uuid_value CHAR(36);
                DECLARE reference_value VARCHAR(150);
                DECLARE reason_value TEXT;
                DECLARE evidence_value TEXT;
                DECLARE recorded_value VARCHAR(32);
                DECLARE recorded_datetime DATETIME(6);
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE version_value BIGINT UNSIGNED;
                DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE fee_id_value BIGINT UNSIGNED;
                DECLARE posting_id_value BIGINT UNSIGNED;
                DECLARE match_id_value BIGINT UNSIGNED;
                DECLARE source_digest CHAR(64);
                DECLARE opening_digest CHAR(64);
                DECLARE envelope_bytes LONGTEXT;
                SAVEPOINT water_authorized_bank_fee;
                ROLLBACK TO SAVEPOINT water_authorized_bank_fee;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION
                    BEGIN
                        ROLLBACK TO SAVEPOINT water_authorized_bank_fee;
                        RELEASE SAVEPOINT water_authorized_bank_fee;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(JSON_VALID(p_payload), 0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank fee payload invalid';
                    END IF;
                    CALL financial_consume_operation_permit(p_ticket, 'bank_fee_record', p_actor, p_period, SHA2(p_payload, 256));
                    IF NOT COALESCE(JSON_TYPE(p_payload) = 'ARRAY' AND JSON_LENGTH(p_payload) = 7
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[0]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[1]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[2]')) = 'STRING'
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[3]')) = 'STRING'
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[4]')) = 'STRING'
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[5]')) = 'STRING'
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[6]')) = 'STRING'
                        AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[2]'))) BETWEEN 3 AND 150
                        AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[3]'))) BETWEEN 10 AND 500
                        AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[4]'))) BETWEEN 10 AND 2000
                        AND REGEXP_LIKE(JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[5]')), '^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$', 'c')
                        AND REGEXP_LIKE(JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[6]')), '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[.][0-9]{6}Z$', 'c'), 0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank fee payload invalid';
                    END IF;
                    SET statement_id_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[0]'));
                    SET line_id_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[1]'));
                    SET reference_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[2]'));
                    SET reason_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[3]'));
                    SET evidence_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[4]'));
                    SET uuid_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[5]'));
                    SET recorded_value = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[6]'));
                    SET recorded_datetime = STR_TO_DATE(recorded_value, '%Y-%m-%dT%H:%i:%s.%fZ');
                    SELECT fence_epoch INTO epoch_value FROM financial_scopes WHERE scope_key = 'water' FOR UPDATE;
                    SELECT version INTO version_value FROM financial_periods WHERE id = p_period FOR UPDATE;
                    SELECT id INTO issuance_id FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    SELECT b.treasury_account_id, b.imported_by, b.content_hash, b.from_date, b.to_date,
                        l.bank_reference, l.amount_minor, l.booked_on, a.opening_on, a.code, a.opening_minor,
                        a.opened_by, a.opening_reference, a.opening_evidence
                        INTO account_id_value, importer_value, statement_hash_value, from_value, to_value,
                        bank_reference_value, debit_value, booked_value, account_open, account_code, account_minor,
                        account_actor, account_reference, account_evidence
                        FROM bank_statements b JOIN bank_statement_lines l ON l.bank_statement_id = b.id
                        JOIN treasury_accounts a ON a.id = b.treasury_account_id AND a.channel = 'bank'
                        WHERE b.id = statement_id_value AND l.id = line_id_value AND l.treasury_account_id = a.id FOR UPDATE;
                    IF issuance_id IS NULL OR account_id_value IS NULL OR importer_value = p_actor
                        OR debit_value >= 0 OR debit_value < -99999999999999
                        OR booked_value < account_open OR booked_value < from_value OR booked_value > to_value
                        OR recorded_datetime IS NULL OR booked_value > DATE(DATE_ADD(recorded_datetime, INTERVAL 3 HOUR))
                        OR NOT EXISTS (SELECT 1 FROM financial_periods q WHERE q.id = p_period
                            AND booked_value >= q.start_on AND booked_value < q.next_on FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM bank_statement_matches WHERE bank_statement_line_id = line_id_value FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_bank_fees WHERE bank_statement_line_id = line_id_value FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM financial_posting_operations o WHERE BINARY o.operation_uuid = BINARY uuid_value FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_postings q WHERE q.treasury_account_id = account_id_value
                            AND q.amount_minor = debit_value AND NOT EXISTS (SELECT 1 FROM bank_statement_matches x
                                WHERE x.treasury_posting_id = q.id) FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank fee destination or source invalid';
                    END IF;
                    IF EXISTS (SELECT 1 FROM treasury_bank_fees WHERE reference = __REFERENCE_FEE__ FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_accounts WHERE opening_reference = __REFERENCE_ACCOUNT__ FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM treasury_postings WHERE evidence_reference = __REFERENCE_POSTING__ FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM cash_handovers WHERE reference = __REFERENCE_HANDOVER__ FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payment_refunds WHERE disbursement_reference = __REFERENCE_REFUND__ FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE evidence_reference = __REFERENCE_LATE__ FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank fee reference already used';
                    END IF;
                    SET opening_digest = SHA2(__OPENING__, 256);
                    IF NOT EXISTS (SELECT 1 FROM financial_posting_events e
                        JOIN financial_posting_operations o ON o.operation_uuid = e.operation_uuid
                        WHERE e.scope_key = 'water' AND e.source_type = 'treasury_opening'
                        AND BINARY e.source_id = BINARY CAST(account_id_value AS CHAR)
                        AND e.leg = 'opening' AND e.amount_minor = account_minor
                        AND BINARY e.source_hash = BINARY opening_digest AND o.effective_on = account_open FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank fee opening not registered';
                    END IF;
                    INSERT INTO treasury_bank_fees (treasury_account_id, bank_statement_line_id, amount_minor,
                        charged_on, reference, reason, evidence, approved_by, created_at, updated_at)
                    VALUES (account_id_value, line_id_value, -debit_value, booked_value, reference_value,
                        reason_value, evidence_value, p_actor, recorded_datetime, recorded_datetime);
                    SET fee_id_value = LAST_INSERT_ID();
                    INSERT INTO treasury_postings (treasury_account_id, treasury_bank_fee_id, kind, amount_minor,
                        effective_on, evidence_reference, posted_by, created_at, updated_at)
                    VALUES (account_id_value, fee_id_value, 'bank_fee', debit_value, booked_value,
                        reference_value, p_actor, recorded_datetime, recorded_datetime);
                    SET posting_id_value = LAST_INSERT_ID();
                    INSERT INTO bank_statement_matches (bank_statement_line_id, treasury_posting_id, matched_by,
                        evidence, created_at, updated_at)
                    VALUES (line_id_value, posting_id_value, p_actor, evidence_value, recorded_datetime, recorded_datetime);
                    SET match_id_value = LAST_INSERT_ID();
                    INSERT INTO audit_events (actor_user_id, event, entity_type, entity_id, `after`, source, occurred_at, created_at, updated_at)
                    VALUES (p_actor, 'treasury.bank_fee_recorded', 'treasury_bank_fee', CAST(fee_id_value AS CHAR),
                        JSON_OBJECT('treasury_account_id', account_id_value, 'bank_statement_line_id', line_id_value,
                            'amount_minor', -debit_value, 'charged_on', CAST(booked_value AS CHAR), 'reference', reference_value,
                            'reason', reason_value, 'evidence', evidence_value, 'approved_by', p_actor,
                            'posting_id', posting_id_value, 'match_id', match_id_value,
                            'subscriber_posting_created', JSON_EXTRACT('false', '$')),
                        'internal', recorded_datetime, recorded_datetime, recorded_datetime);
                    SET source_digest = SHA2(__EFFECT__, 256);
                    SET envelope_bytes = __ENVELOPE__;
                    CALL financial_record_operation(uuid_value, 'water', p_period, booked_value, epoch_value,
                        version_value, recorded_value, SHA2(envelope_bytes, 256), envelope_bytes);
                    RELEASE SAVEPOINT water_authorized_bank_fee;
                    SELECT fee_id_value AS id;
                END;
            END
            SQL;
        $replacements = ['__OPENING__' => $opening, '__EFFECT__' => $effect, '__ENVELOPE__' => $envelope];
        foreach ([
            'FEE' => ['treasury_bank_fees', 'reference'], 'ACCOUNT' => ['treasury_accounts', 'opening_reference'],
            'POSTING' => ['treasury_postings', 'evidence_reference'], 'HANDOVER' => ['cash_handovers', 'reference'],
            'REFUND' => ['payment_refunds', 'disbursement_reference'], 'LATE' => ['late_receipt_reviews', 'evidence_reference'],
        ] as $key => [$table, $column]) {
            $row = DB::table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', $table)->where('COLUMN_NAME', $column)->sole();
            if ($row->CHARACTER_SET_NAME !== 'utf8mb4' || ! preg_match('/\Autf8mb4_[a-z0-9_]+\z/', $row->COLLATION_NAME)) {
                throw new \LogicException('Bank fee reference collation unsupported.');
            }
            $replacements['__REFERENCE_'.$key.'__'] = 'CONVERT(reference_value USING utf8mb4) COLLATE '.$row->COLLATION_NAME;
        }
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, $replacements));
    }

    public function execute(Connection $connection, string $ticket, int $actor, int $period, string $bytes): int
    {
        if (! app()->environment(['testing', 'staging']) || $connection->transactionLevel() !== 0) {
            throw new \DomainException('authorized_bank_fee_context_invalid');
        }
        return $connection->transaction(function () use ($connection, $ticket, $actor, $period, $bytes): int {
            $statement = $connection->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?)');
            try {
                $statement->execute([$ticket, $actor, $period, $bytes]);
                $id = (int) $statement->fetchColumn();
            } finally {
                $statement->closeCursor();
            }
            if ($id <= 0) throw new \DomainException('authorized_bank_fee_result_invalid');
            return $id;
        });
    }
}
