<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Persist a complete allocation snapshot in a single restricted capability.
 * The PHP gate independently recomputes the deterministic allocation plan.
 * The procedure checks the actual source ownership and monetary conservation;
 * it does not independently authorize the caller or certify FIFO ordering.
 */
final class FinancialAllocationSnapshotRoutine
{
    public const NAME = 'financial_append_allocation_snapshot';

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new \LogicException('Allocation routine requires MySQL.');
        DB::unprepared('CREATE PROCEDURE '.self::NAME."(
            IN p_subscriber BIGINT UNSIGNED, IN p_period BIGINT UNSIGNED,
            IN p_payload LONGTEXT, IN p_created DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE locked_subscriber BIGINT UNSIGNED DEFAULT NULL;
                DECLARE prior_revision BIGINT UNSIGNED DEFAULT 0;
                DECLARE new_revision_id BIGINT UNSIGNED;
                DECLARE available DECIMAL(65,0);
                DECLARE allocated DECIMAL(65,0);
                DECLARE unallocated DECIMAL(65,0);
                DECLARE actual_allocated DECIMAL(65,0) DEFAULT 0;
                DECLARE actual_unallocated DECIMAL(65,0) DEFAULT 0;
                DECLARE i INT DEFAULT 0;
                DECLARE row_count INT;
                DECLARE member JSON;
                DECLARE payment_id_value BIGINT UNSIGNED;
                DECLARE transfer_id_value BIGINT UNSIGNED;
                DECLARE held_id_value BIGINT UNSIGNED;
                DECLARE invoice_id_value BIGINT UNSIGNED;
                DECLARE amount_value DECIMAL(65,0);
                SAVEPOINT water_allocation_snapshot;
                ROLLBACK TO SAVEPOINT water_allocation_snapshot;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION
                    BEGIN
                        ROLLBACK TO SAVEPOINT water_allocation_snapshot;
                        RELEASE SAVEPOINT water_allocation_snapshot;
                        RESIGNAL;
                    END;
                    SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO locked_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN'
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE)
                        FOR UPDATE;
                    SELECT id INTO locked_subscriber FROM subscribers WHERE id = p_subscriber AND deleted_at IS NULL FOR UPDATE;
                    IF locked_scope IS NULL OR locked_period IS NULL OR locked_subscriber IS NULL OR p_created IS NULL
                        OR COALESCE(JSON_VALID(p_payload), 0) <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation snapshot destination invalid';
                    END IF;
                    IF NOT COALESCE(JSON_TYPE(p_payload) = 'ARRAY' AND JSON_LENGTH(p_payload) = 5
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[0]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[0]')) = CAST(p_subscriber AS CHAR)
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[1]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[2]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[3]')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND JSON_TYPE(JSON_EXTRACT(p_payload, '$[4]')) = 'ARRAY', 0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation snapshot payload invalid';
                    END IF;
                    SET available = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[1]'));
                    SET allocated = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[2]'));
                    SET unallocated = JSON_UNQUOTE(JSON_EXTRACT(p_payload, '$[3]'));
                    SET row_count = JSON_LENGTH(p_payload, '$[4]');
                    IF available < 0 OR allocated < 0 OR unallocated < 0
                        OR available <> allocated + unallocated OR available > 9223372036854775807 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation snapshot totals invalid';
                    END IF;
                    SELECT revision INTO prior_revision FROM payment_allocation_revisions
                        WHERE subscriber_id = p_subscriber ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                    INSERT INTO payment_allocation_revisions
                        (subscriber_id, revision, allocation_hash, available_minor, allocated_minor, unallocated_minor, created_at)
                    VALUES (p_subscriber, prior_revision + 1, SHA2(p_payload, 256), available, allocated, unallocated, p_created);
                    SET new_revision_id = LAST_INSERT_ID();
                    WHILE i < row_count DO
                        SET member = JSON_EXTRACT(p_payload, CONCAT('$[4][', i, ']'));
                        IF NOT COALESCE(JSON_TYPE(member) = 'OBJECT'
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.payment_id')) IN ('NULL', 'INTEGER', 'UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.account_transfer_id')) IN ('NULL', 'INTEGER', 'UNSIGNED INTEGER')
                            AND COALESCE(JSON_TYPE(JSON_EXTRACT(member, '$.held_cash_credit_id')), 'NULL') IN ('NULL', 'INTEGER', 'UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.invoice_id')) IN ('NULL', 'INTEGER', 'UNSIGNED INTEGER')
                            AND JSON_TYPE(JSON_EXTRACT(member, '$.amount_minor')) IN ('INTEGER', 'UNSIGNED INTEGER'), 0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation snapshot member invalid';
                        END IF;
                        SET payment_id_value = NULLIF(JSON_UNQUOTE(JSON_EXTRACT(member, '$.payment_id')), 'null');
                        SET transfer_id_value = NULLIF(JSON_UNQUOTE(JSON_EXTRACT(member, '$.account_transfer_id')), 'null');
                        SET held_id_value = NULLIF(JSON_UNQUOTE(JSON_EXTRACT(member, '$.held_cash_credit_id')), 'null');
                        SET invoice_id_value = NULLIF(JSON_UNQUOTE(JSON_EXTRACT(member, '$.invoice_id')), 'null');
                        SET amount_value = JSON_UNQUOTE(JSON_EXTRACT(member, '$.amount_minor'));
                        IF amount_value <= 0 OR amount_value > 9223372036854775807
                            OR ((payment_id_value IS NOT NULL) + (transfer_id_value IS NOT NULL) + (held_id_value IS NOT NULL)) <> 1
                            OR (payment_id_value IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payments p
                                WHERE p.id = payment_id_value AND p.subscriber_id = p_subscriber
                                AND p.deleted_at IS NULL AND p.voided_at IS NULL
                                AND NOT EXISTS (SELECT 1 FROM payment_account_transfers tr WHERE tr.payment_id = p.id)))
                            OR (transfer_id_value IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payment_account_transfers tr
                                WHERE tr.id = transfer_id_value AND tr.to_subscriber_id = p_subscriber))
                            OR (held_id_value IS NOT NULL AND NOT EXISTS (SELECT 1 FROM treasury_held_cash_credits h
                                WHERE h.id = held_id_value AND h.subscriber_id = p_subscriber))
                            OR (invoice_id_value IS NOT NULL AND NOT EXISTS (SELECT 1 FROM invoices inv
                                WHERE inv.id = invoice_id_value AND inv.subscriber_id = p_subscriber
                                AND inv.deleted_at IS NULL AND inv.status NOT IN ('draft', 'cancelled'))) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation snapshot source invalid';
                        END IF;
                        INSERT INTO payment_allocations
                            (revision_id, position, payment_id, account_transfer_id, held_cash_credit_id, invoice_id, amount_minor)
                        VALUES (new_revision_id, i + 1, payment_id_value, transfer_id_value, held_id_value, invoice_id_value, amount_value);
                        IF invoice_id_value IS NULL THEN
                            SET actual_unallocated = actual_unallocated + amount_value;
                        ELSE
                            SET actual_allocated = actual_allocated + amount_value;
                        END IF;
                        SET i = i + 1;
                    END WHILE;
                    IF actual_allocated <> allocated OR actual_unallocated <> unallocated
                        OR EXISTS (SELECT 1 FROM payments p WHERE p.subscriber_id = p_subscriber
                            AND p.deleted_at IS NULL AND p.voided_at IS NULL
                            AND NOT EXISTS (SELECT 1 FROM payment_account_transfers tr WHERE tr.payment_id = p.id)
                            AND p.amount * 100 - COALESCE((SELECT SUM(r.amount * 100) FROM payment_refunds r WHERE r.payment_id = p.id), 0)
                                <> COALESCE((SELECT SUM(a.amount_minor) FROM payment_allocations a
                                    WHERE a.revision_id = new_revision_id AND a.payment_id = p.id), 0))
                        OR EXISTS (SELECT 1 FROM payment_account_transfers tr WHERE tr.to_subscriber_id = p_subscriber
                            AND tr.amount * 100 <> COALESCE((SELECT SUM(a.amount_minor) FROM payment_allocations a
                                WHERE a.revision_id = new_revision_id AND a.account_transfer_id = tr.id), 0))
                        OR EXISTS (SELECT 1 FROM treasury_held_cash_credits h WHERE h.subscriber_id = p_subscriber
                            AND h.amount * 100 <> COALESCE((SELECT SUM(a.amount_minor) FROM payment_allocations a
                                WHERE a.revision_id = new_revision_id AND a.held_cash_credit_id = h.id), 0))
                        OR EXISTS (SELECT 1 FROM invoices inv WHERE inv.subscriber_id = p_subscriber AND inv.deleted_at IS NULL
                            AND inv.status NOT IN ('draft', 'cancelled')
                            AND inv.total_amount * 100 < COALESCE((SELECT SUM(a.amount_minor) FROM payment_allocations a
                                WHERE a.revision_id = new_revision_id AND a.invoice_id = inv.id), 0)) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation snapshot does not conserve money';
                    END IF;
                    RELEASE SAVEPOINT water_allocation_snapshot;
                    SELECT new_revision_id AS id;
                END;
            END");
    }

    public function append(int $subscriberId, int $available, int $allocated, int $unallocated, array $rows, string $hash): int
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $payload = json_encode([$subscriberId, $available, $allocated, $unallocated, $rows], JSON_THROW_ON_ERROR);
        if (! hash_equals($hash, hash('sha256', $payload))) throw new \LogicException('Allocation payload mismatch.');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?)');
        try {
            $statement->execute([$subscriberId, $context['period_id'], $payload, now()->format('Y-m-d H:i:s')]);
            $id = (int) $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        $revision = DB::table('payment_allocation_revisions')->where('id', $id)->lockForUpdate()->sole();
        if ((int) $revision->subscriber_id !== $subscriberId || ! hash_equals($hash, $revision->allocation_hash)
            || ! app(AllocationSnapshotIntegrity::class)->valid($revision)) {
            throw new \DomainException('financial_allocation_routine_mismatch');
        }
        return $id;
    }
}
