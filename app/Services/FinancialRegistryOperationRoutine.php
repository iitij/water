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
                    -- An ordinary receipt can register only its own authorized ledger leg.
                    IF EXISTS (SELECT 1 FROM payments d WHERE BINARY d.sync_uuid=BINARY p_uuid
                        AND NOT EXISTS (SELECT 1 FROM noncash_collection_claims c WHERE BINARY c.sync_uuid=BINARY p_uuid)
                        AND NOT EXISTS (SELECT 1 FROM late_receipt_reviews r WHERE BINARY r.sync_uuid=BINARY p_uuid) FOR UPDATE) THEN
                        IF leg_count<>1 OR NOT EXISTS (SELECT 1 FROM payments d
                            JOIN financial_operation_permits t ON t.settlement_receipt_id=d.id
                            JOIN transactions x ON x.reference_id=d.id AND HEX(x.reference_type)='".strtoupper(bin2hex(\App\Models\Payment::class))."'
                                AND x.type='payment' AND x.deleted_at IS NULL
                            WHERE BINARY d.sync_uuid=BINARY p_uuid AND d.deleted_at IS NULL AND d.voided_at IS NULL
                            AND d.payment_method='cash' AND d.payment_date=p_effective
                            AND t.operation_type='cash_receipt' AND t.settlement_kind='cash_receipt' AND t.actor_id=d.user_id
                            AND t.consumed_at IS NOT NULL AND t.consumed_at<=t.expires_at
                            AND t.period_id=p_period AND t.fence_epoch=p_epoch AND t.period_version=p_version
                            AND x.amount=d.amount AND x.subscriber_id=d.subscriber_id
                            AND JSON_CONTAINS(JSON_EXTRACT(p_payload,'$.legs'), JSON_OBJECT(
                                'source_type','ledger_transaction','source_id',CAST(x.id AS CHAR),'leg','subscriber',
                                'amount_minor',CAST(CAST(d.amount*100 AS SIGNED) AS CHAR),'currency','YER')) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial cash receipt registry incomplete';
                        END IF;
                    END IF;
                    -- Settlement registration requires the complete authorized source,
                    -- not merely a valid receipt or a syntactically valid envelope.
                    IF EXISTS (SELECT 1 FROM noncash_collection_claims WHERE BINARY sync_uuid=BINARY p_uuid FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM late_receipt_reviews WHERE BINARY sync_uuid=BINARY p_uuid FOR UPDATE) THEN
                        IF NOT EXISTS (SELECT 1 FROM payments d
                            JOIN financial_operation_permits t ON t.settlement_receipt_id=d.id
                            WHERE BINARY d.sync_uuid=BINARY p_uuid AND d.deleted_at IS NULL AND d.voided_at IS NULL
                            AND d.cash_session_id IS NULL AND d.payment_date=p_effective
                            AND t.operation_type='collection_settlement' AND t.consumed_at IS NOT NULL
                            AND t.consumed_at<=t.expires_at AND t.period_id=p_period AND t.fence_epoch=p_epoch
                            AND t.period_version=p_version
                            AND ((t.settlement_kind='claim' AND EXISTS (SELECT 1 FROM noncash_collection_claims c
                                    WHERE c.payment_id=d.id AND c.status='cleared' AND c.decided_by=t.actor_id
                                    AND BINARY c.sync_uuid=BINARY p_uuid AND BINARY SHA2(c.decision_evidence,256)=BINARY t.settlement_evidence_hash))
                                OR (t.settlement_kind IN ('late_bank','late_cash','already_counted')
                                    AND EXISTS (SELECT 1 FROM late_receipt_reviews r WHERE r.payment_id=d.id
                                        AND r.status='approved' AND r.decided_by=t.actor_id AND BINARY r.sync_uuid=BINARY p_uuid
                                        AND BINARY SHA2(r.evidence,256)=BINARY t.settlement_evidence_hash
                                        AND r.settlement_method=CASE t.settlement_kind WHEN 'late_bank' THEN 'verified_non_cash'
                                            WHEN 'late_cash' THEN 'separate_handover' ELSE 'already_counted' END)))
                            AND leg_count=IF(t.settlement_kind='already_counted',1,2)
                            AND EXISTS (SELECT 1 FROM transactions x
                                WHERE x.reference_id=d.id AND HEX(x.reference_type)='".strtoupper(bin2hex(\App\Models\Payment::class))."'
                                AND x.type='payment' AND x.deleted_at IS NULL AND x.amount=d.amount
                                AND x.subscriber_id=d.subscriber_id
                                AND JSON_CONTAINS(JSON_EXTRACT(p_payload,'$.legs'), JSON_OBJECT(
                                    'source_type','ledger_transaction','source_id',CAST(x.id AS CHAR),'leg','subscriber',
                                    'amount_minor',CAST(CAST(d.amount*100 AS SIGNED) AS CHAR),'currency','YER')))
                            AND (t.settlement_kind='already_counted'
                                OR EXISTS (SELECT 1 FROM treasury_postings x
                                    LEFT JOIN treasury_bank_collections b ON b.id=x.treasury_bank_collection_id
                                    LEFT JOIN treasury_late_cash_receipts l ON l.id=x.treasury_late_cash_receipt_id
                                    LEFT JOIN late_receipt_reviews r ON r.id=l.late_receipt_review_id
                                    WHERE x.amount_minor=d.amount*100 AND x.effective_on=p_effective
                                    AND ((t.settlement_kind IN ('claim','late_bank') AND x.kind='bank_collection' AND b.payment_id=d.id)
                                        OR (t.settlement_kind='late_cash' AND x.kind='late_cash_receipt' AND r.payment_id=d.id))
                                    AND JSON_CONTAINS(JSON_EXTRACT(p_payload,'$.legs'), JSON_OBJECT(
                                        'source_type','treasury_posting','source_id',CAST(x.id AS CHAR),'leg','treasury',
                                        'amount_minor',CAST(CAST(d.amount*100 AS SIGNED) AS CHAR),'currency','YER'))))
                            FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial settlement registry incomplete';
                        END IF;
                    END IF;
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
