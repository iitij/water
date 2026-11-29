<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Shared operation-level registry write. An entire immutable envelope and
 * its members are inserted together, not independent table CRUD capabilities.
 * The existing gate and source triggers remain mandatory. This does not
 * authenticate an arbitrary raw caller as a business actor.
 */
final class FinancialRegistryOperationRoutine
{
    public const NAME = 'financial_record_operation';

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new \LogicException('Registry operation routine requires MySQL.');
        DB::unprepared('CREATE PROCEDURE '.self::NAME."(
            IN p_uuid CHAR(36), IN p_scope VARCHAR(64), IN p_period BIGINT UNSIGNED,
            IN p_effective DATE, IN p_epoch BIGINT UNSIGNED, IN p_version BIGINT UNSIGNED,
            IN p_recorded VARCHAR(32), IN p_hash CHAR(64), IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE leg_count INT;
                DECLARE i INT DEFAULT 0;
                DECLARE member JSON;
                IF COALESCE(JSON_VALID(p_payload), 0) <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial registry evidence is immutable or fenced';
                END IF;
                SET leg_count = JSON_LENGTH(p_payload, '$.legs');
                IF NOT COALESCE(JSON_TYPE(JSON_EXTRACT(p_payload, '$.legs')) = 'ARRAY'
                    AND leg_count BETWEEN 1 AND 10000, 0) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial registry evidence is immutable or fenced';
                END IF;
                -- Require a real caller transaction: in autocommit mode a
                -- SAVEPOINT cannot survive to the following statement.
                SAVEPOINT water_registry_operation;
                ROLLBACK TO SAVEPOINT water_registry_operation;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION
                    BEGIN
                        ROLLBACK TO SAVEPOINT water_registry_operation;
                        RELEASE SAVEPOINT water_registry_operation;
                        RESIGNAL;
                    END;
                    INSERT INTO financial_posting_operations
                        (operation_uuid, period_id, scope_key, effective_on, fence_epoch,
                         period_version, recorded_at_utc, payload_hash, canonical_payload)
                    VALUES (p_uuid, p_period, p_scope, p_effective, p_epoch,
                        p_version, p_recorded, p_hash, p_payload);
                    WHILE i < leg_count DO
                        SET member = JSON_EXTRACT(p_payload, CONCAT('$.legs[', i, ']'));
                        IF NOT COALESCE(JSON_TYPE(member) = 'OBJECT'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.source_type')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.source_id')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.leg')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.amount_minor')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.currency')) = 'STRING'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.source_hash')) = 'STRING'
                            AND REGEXP_LIKE(JSON_UNQUOTE(JSON_EXTRACT(member, '$.amount_minor')), '^(0|-?[1-9][0-9]*)$', 'c'), 0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial registry member invalid';
                        END IF;
                        INSERT INTO financial_posting_events
                            (operation_uuid, scope_key, source_type, source_id, leg,
                             amount_minor, currency, source_hash)
                        VALUES (p_uuid, p_scope,
                            JSON_UNQUOTE(JSON_EXTRACT(member, '$.source_type')),
                            JSON_UNQUOTE(JSON_EXTRACT(member, '$.source_id')),
                            JSON_UNQUOTE(JSON_EXTRACT(member, '$.leg')),
                            JSON_UNQUOTE(JSON_EXTRACT(member, '$.amount_minor')),
                            JSON_UNQUOTE(JSON_EXTRACT(member, '$.currency')),
                            JSON_UNQUOTE(JSON_EXTRACT(member, '$.source_hash')));
                        SET i = i + 1;
                    END WHILE;
                    RELEASE SAVEPOINT water_registry_operation;
                END;
            END");
    }

    public function record(array $context, string $uuid, string $bytes, string $hash, string $recordedAt): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        if (FinancialWriteGate::currentContext() !== $context) {
            throw new \DomainException('posting_gate_context_mismatch');
        }
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$uuid, $context['scope'], $context['period_id'], $context['effective_on'],
                $context['epoch'], $context['version'], $recordedAt, $hash, $bytes]);
        } finally {
            $statement->closeCursor();
        }
    }
}
