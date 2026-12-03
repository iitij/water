<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Atomic bank-statement import pilot. The independently authorized payload
 * includes the exact existing canonical statement and line representation.
 * No generic SQL, table name or audit event is accepted from the executor.
 * Installation and use are restricted to the staging/QA candidate.
 */
final class FinancialAuthorizedBankImport
{
    public const NAME = 'financial_import_authorized_bank_statement';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Authorized bank import requires candidate MySQL environment.');
        }
        // Routine locals otherwise inherit the database default collation,
        // which may differ from the actual Laravel-created reference columns.
        // Preserve the column's duplicate/reference equality semantics.
        $referenceCollation = $this->referenceCollation('bank_statements', 'reference');
        $lineCollation = $this->referenceCollation('bank_statement_lines', 'bank_reference');
        DB::unprepared('CREATE PROCEDURE '.self::NAME."(
            IN p_ticket CHAR(64), IN p_actor BIGINT UNSIGNED,
            IN p_period BIGINT UNSIGNED, IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE doc JSON;
                DECLARE statement_members JSON;
                DECLARE member JSON;
                DECLARE account_id BIGINT UNSIGNED;
                DECLARE account_open DATE DEFAULT NULL;
                DECLARE from_on DATE;
                DECLARE to_on DATE;
                DECLARE ref_value VARCHAR(150) CHARACTER SET utf8mb4 COLLATE {$referenceCollation};
                DECLARE evidence_value TEXT;
                DECLARE opening DECIMAL(65,0);
                DECLARE closing DECIMAL(65,0);
                DECLARE net DECIMAL(65,0) DEFAULT 0;
                DECLARE new_id BIGINT UNSIGNED;
                DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE line_ref VARCHAR(150) CHARACTER SET utf8mb4 COLLATE {$lineCollation};
                DECLARE line_on DATE;
                DECLARE line_amount DECIMAL(65,0);
                DECLARE line_description TEXT;
                DECLARE i INT DEFAULT 0;
                DECLARE line_count INT;
                DECLARE digest CHAR(64);
                DECLARE recorded DATETIME;
                SAVEPOINT water_authorized_bank_import;
                ROLLBACK TO SAVEPOINT water_authorized_bank_import;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION
                    BEGIN
                        ROLLBACK TO SAVEPOINT water_authorized_bank_import;
                        RELEASE SAVEPOINT water_authorized_bank_import;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(JSON_VALID(p_payload), 0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank import payload invalid';
                    END IF;
                    SET digest = SHA2(p_payload, 256);
                    CALL financial_consume_operation_permit(p_ticket, 'bank_statement_import', p_actor, p_period, digest);
                    IF NOT COALESCE(JSON_TYPE(p_payload) = 'ARRAY' AND JSON_LENGTH(p_payload) = 2, 0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank import payload invalid';
                    END IF;
                    SET doc = JSON_EXTRACT(p_payload, '$[0]');
                    SET statement_members = JSON_EXTRACT(p_payload, '$[1]');
                    IF NOT COALESCE(JSON_TYPE(doc) = 'OBJECT' AND JSON_LENGTH(doc) = 8
                        AND JSON_TYPE(statement_members) = 'ARRAY' AND JSON_LENGTH(statement_members) <= 1000
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.treasury_account_id')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.imported_by')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND BINARY JSON_UNQUOTE(JSON_EXTRACT(doc, '$.imported_by')) = BINARY CAST(p_actor AS CHAR)
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.reference')) = 'STRING'
                        AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(doc, '$.reference'))) BETWEEN 3 AND 150
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.evidence')) = 'STRING'
                        AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(doc, '$.evidence'))) BETWEEN 10 AND 2000
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.from_date')) = 'STRING'
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.to_date')) = 'STRING'
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.opening_minor')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_TYPE(JSON_EXTRACT(doc, '$.closing_minor')) IN ('INTEGER', 'UNSIGNED INTEGER'), 0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank import document invalid';
                    END IF;
                    SET account_id = JSON_UNQUOTE(JSON_EXTRACT(doc, '$.treasury_account_id'));
                    SET ref_value = JSON_UNQUOTE(JSON_EXTRACT(doc, '$.reference'));
                    SET evidence_value = JSON_UNQUOTE(JSON_EXTRACT(doc, '$.evidence'));
                    SET from_on = JSON_UNQUOTE(JSON_EXTRACT(doc, '$.from_date'));
                    SET to_on = JSON_UNQUOTE(JSON_EXTRACT(doc, '$.to_date'));
                    SET opening = JSON_UNQUOTE(JSON_EXTRACT(doc, '$.opening_minor'));
                    SET closing = JSON_UNQUOTE(JSON_EXTRACT(doc, '$.closing_minor'));
                    SET line_count = JSON_LENGTH(statement_members);
                    SET recorded = UTC_TIMESTAMP();
                    SELECT id INTO issuance_id FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    SELECT opening_on INTO account_open FROM treasury_accounts WHERE id = account_id AND channel = 'bank' FOR UPDATE;
                    IF issuance_id IS NULL OR account_open IS NULL OR from_on IS NULL OR to_on IS NULL
                        OR from_on < account_open OR from_on > to_on
                        OR BINARY CAST(from_on AS CHAR) <> BINARY JSON_UNQUOTE(JSON_EXTRACT(doc, '$.from_date'))
                        OR BINARY CAST(to_on AS CHAR) <> BINARY JSON_UNQUOTE(JSON_EXTRACT(doc, '$.to_date'))
                        OR ABS(opening) > 99999999999999 OR ABS(closing) > 99999999999999
                        OR NOT EXISTS (SELECT 1 FROM financial_periods p WHERE p.id = p_period
                            AND to_on >= p.start_on AND to_on < p.next_on FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM bank_statements b WHERE b.treasury_account_id = account_id
                            AND (b.reference = ref_value COLLATE {$referenceCollation} OR (b.from_date <= to_on AND b.to_date >= from_on)) FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM bank_statements b WHERE b.treasury_account_id = account_id
                            AND ((b.to_date = DATE_SUB(from_on, INTERVAL 1 DAY) AND b.closing_minor <> opening)
                                OR (b.from_date = DATE_ADD(to_on, INTERVAL 1 DAY) AND b.opening_minor <> closing)) FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank import destination or continuity invalid';
                    END IF;
                    INSERT INTO bank_statements
                        (treasury_account_id, reference, from_date, to_date, opening_minor,
                         closing_minor, evidence, imported_by, content_hash, created_at, updated_at)
                    VALUES (account_id, ref_value, from_on, to_on, opening, closing, evidence_value,
                        p_actor, digest, recorded, recorded);
                    SET new_id = LAST_INSERT_ID();
                    WHILE i < line_count DO
                        SET member = JSON_EXTRACT(statement_members, CONCAT('$[', i, ']'));
                        IF NOT COALESCE(JSON_TYPE(member) = 'OBJECT' AND JSON_LENGTH(member) = 5
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.treasury_account_id')) IN ('INTEGER', 'UNSIGNED INTEGER')
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(member, '$.treasury_account_id')) = BINARY CAST(account_id AS CHAR)
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.bank_reference')) = 'STRING'
                            AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(member, '$.bank_reference'))) BETWEEN 1 AND 150
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.booked_on')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.amount_minor')) IN ('INTEGER', 'UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.description')) IN ('NULL', 'STRING'), 0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank import member invalid';
                        END IF;
                        SET line_ref = JSON_UNQUOTE(JSON_EXTRACT(member, '$.bank_reference'));
                        SET line_on = JSON_UNQUOTE(JSON_EXTRACT(member, '$.booked_on'));
                        SET line_amount = JSON_UNQUOTE(JSON_EXTRACT(member, '$.amount_minor'));
                        SET line_description = IF(JSON_TYPE(JSON_EXTRACT(member, '$.description')) = 'NULL',
                            NULL, JSON_UNQUOTE(JSON_EXTRACT(member, '$.description')));
                        IF line_on IS NULL OR line_on < from_on OR line_on > to_on
                            OR BINARY CAST(line_on AS CHAR) <> BINARY JSON_UNQUOTE(JSON_EXTRACT(member, '$.booked_on'))
                            OR line_amount = 0 OR ABS(line_amount) > 99999999999999
                            OR CHAR_LENGTH(line_description) > 500
                            OR EXISTS (SELECT 1 FROM bank_statement_lines l WHERE l.treasury_account_id = account_id
                                AND l.bank_reference = line_ref COLLATE {$lineCollation} FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank import member invalid';
                        END IF;
                        INSERT INTO bank_statement_lines
                            (bank_statement_id, treasury_account_id, bank_reference, booked_on,
                             amount_minor, description, created_at, updated_at)
                        VALUES (new_id, account_id, line_ref, line_on, line_amount, line_description, recorded, recorded);
                        SET net = net + line_amount;
                        SET i = i + 1;
                    END WHILE;
                    IF opening + net <> closing THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bank import totals do not reconcile';
                    END IF;
                    INSERT INTO audit_events
                        (actor_user_id, event, entity_type, entity_id, \x60after\x60, source, occurred_at, created_at, updated_at)
                    VALUES (p_actor, 'bank_statement.imported', 'bank_statement', CAST(new_id AS CHAR),
                        JSON_SET(doc, '$.content_hash', digest, '$.line_count', line_count), 'internal', recorded, recorded, recorded);
                    RELEASE SAVEPOINT water_authorized_bank_import;
                    SELECT new_id AS statement_id;
                END;
            END");
    }

    private function referenceCollation(string $table, string $column): string
    {
        $row = DB::table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)->where('COLUMN_NAME', $column)->sole();
        $collation = $row->COLLATION_NAME;
        if ($row->CHARACTER_SET_NAME !== 'utf8mb4' || ! is_string($collation)
            || ! preg_match('/\Autf8mb4_[a-z0-9_]+\z/', $collation)) {
            throw new \LogicException('Bank import reference collation unsupported.');
        }
        return $collation;
    }

    /** Call on the dedicated executor identity, not on a web or migration PDO. */
    public function execute(string $ticket, int $actorId, int $periodId, string $canonicalPayload, ?\Illuminate\Database\Connection $connection = null): int
    {
        $connection ??= DB::connection();
        if (! app()->environment(['testing', 'staging']) || $connection->transactionLevel() !== 0) {
            throw new \DomainException('authorized_bank_import_context_invalid');
        }
        return $connection->transaction(function () use ($ticket, $actorId, $periodId, $canonicalPayload, $connection): int {
            $statement = $connection->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?)');
            try {
                $statement->execute([$ticket, $actorId, $periodId, $canonicalPayload]);
                $id = (int) $statement->fetchColumn();
            } finally {
                $statement->closeCursor();
            }
            if ($id <= 0) throw new \DomainException('authorized_bank_import_result_invalid');
            return $id;
        });
    }
}
