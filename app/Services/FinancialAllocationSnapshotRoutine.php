<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Persist a complete allocation snapshot in a single restricted capability.
 * The PHP gate independently recomputes the deterministic allocation plan.
 * The public procedure checks canonical allocation ordering, ownership and conservation.
 * It does not independently authorize the entire parent financial operation.
 */
final class FinancialAllocationSnapshotRoutine
{
    public const NAME = 'financial_append_allocation_snapshot';

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new \LogicException('Allocation routine requires MySQL.');
        $this->installReceiptPlanner();
        DB::unprepared('CREATE PROCEDURE financial_persist_allocation_snapshot"(
            IN p_subscriber BIGINT UNSIGNED, IN p_period BIGINT UNSIGNED,
            IN p_payload LONGTEXT, IN p_created DATETIME, IN p_require_canonical BOOLEAN)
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
                DECLARE anchor_id_value BIGINT UNSIGNED DEFAULT 0;
                DECLARE next_anchor BIGINT UNSIGNED DEFAULT NULL;
                DECLARE anchor_credit BIGINT UNSIGNED;
                DECLARE anchor_revision BIGINT UNSIGNED;
                DECLARE anchor_after DECIMAL(65,0);
                DECLARE previous_after DECIMAL(65,0);
                DECLARE current_applied DECIMAL(65,0);
                DECLARE historical_min DECIMAL(65,0);
                DECLARE credit_date DATETIME;
                DECLARE credit_kind INT;
                DECLARE credit_id BIGINT UNSIGNED;
                DECLARE credit_total DECIMAL(65,0);
                DECLARE credit_remaining DECIMAL(65,0);
                DECLARE credit_target BIGINT UNSIGNED;
                DECLARE expected_invoice BIGINT UNSIGNED;
                DECLARE invoice_remaining DECIMAL(65,0);
                DECLARE previous_date DATETIME DEFAULT NULL;
                DECLARE previous_kind INT DEFAULT NULL;
                DECLARE previous_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE receipt_allocation BOOLEAN DEFAULT FALSE;
                DECLARE derived_payload LONGTEXT;
                DECLARE prior_hash CHAR(64) DEFAULT NULL;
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
                    -- The public entry always requires canonical allocation.
                    -- New receipt posting also enforces it in the private helper.
                    SET receipt_allocation=COALESCE(p_require_canonical,TRUE) OR EXISTS (SELECT 1 FROM payments p
                        WHERE p.subscriber_id=p_subscriber AND p.deleted_at IS NULL AND p.voided_at IS NULL
                            AND NOT EXISTS (SELECT 1 FROM payment_account_transfers t WHERE t.payment_id=p.id)
                            AND NOT EXISTS (SELECT 1 FROM financial_posting_operations o
                                WHERE BINARY o.operation_uuid=BINARY p.sync_uuid));
                    IF receipt_allocation THEN
                        CALL financial_derive_receipt_allocation(p_subscriber,derived_payload);
                        IF NOT COALESCE(BINARY derived_payload=BINARY p_payload,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation deterministic order mismatch';
                        END IF;
                    END IF;
                    SELECT revision,allocation_hash INTO prior_revision,prior_hash FROM payment_allocation_revisions
                        WHERE subscriber_id = p_subscriber ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                    IF receipt_allocation AND prior_hash IS NOT NULL AND BINARY prior_hash=BINARY SHA2(p_payload,256) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation snapshot unchanged';
                    END IF;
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
                        -- Reproduce the existing application allocation order:
                        -- credit date, source kind and ID; explicit target first,
                        -- then oldest outstanding invoice, then unapplied credit.
                        IF receipt_allocation THEN
                        SET credit_target=NULL;
                        IF payment_id_value IS NOT NULL THEN
                            SET credit_kind=0;
                            SET credit_id=payment_id_value;
                            SELECT CAST(p.payment_date AS DATETIME),p.amount*100-
                                COALESCE((SELECT SUM(r.amount*100) FROM payment_refunds r
                                    WHERE r.payment_id=p.id AND r.subscriber_id=p_subscriber),0),p.invoice_id
                                INTO credit_date,credit_total,credit_target
                                FROM payments p WHERE p.id=credit_id FOR UPDATE;
                        ELSEIF transfer_id_value IS NOT NULL THEN
                            SET credit_kind=1;
                            SET credit_id=transfer_id_value;
                            SELECT created_at,amount*100 INTO credit_date,credit_total
                                FROM payment_account_transfers WHERE id=credit_id FOR UPDATE;
                        ELSE
                            SET credit_kind=2;
                            SET credit_id=held_id_value;
                            SELECT CAST(effective_on AS DATETIME),amount*100 INTO credit_date,credit_total
                                FROM treasury_held_cash_credits WHERE id=credit_id FOR UPDATE;
                        END IF;
                        IF credit_date IS NULL OR credit_total<=0
                            OR (previous_date IS NOT NULL AND
                                (credit_date<previous_date OR (credit_date=previous_date AND
                                    (credit_kind<previous_kind OR (credit_kind=previous_kind AND credit_id<previous_id))))) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation credit order invalid';
                        END IF;
                        SET previous_date=credit_date;
                        SET previous_kind=credit_kind;
                        SET previous_id=credit_id;
                        SELECT credit_total-COALESCE(SUM(a.amount_minor),0) INTO credit_remaining
                            FROM payment_allocations a WHERE a.revision_id=new_revision_id
                            AND a.payment_id<=>payment_id_value AND a.account_transfer_id<=>transfer_id_value
                            AND a.held_cash_credit_id<=>held_id_value;
                        IF credit_remaining<=0 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation credit exhausted';
                        END IF;
                        IF credit_target IS NOT NULL THEN
                            SET credit_target=COALESCE((SELECT h.replacement_invoice_id
                                FROM historical_invoice_corrections h JOIN invoices inv ON inv.id=h.replacement_invoice_id
                                WHERE h.original_invoice_id=credit_target AND inv.subscriber_id=p_subscriber
                                AND inv.deleted_at IS NULL AND inv.status NOT IN ('draft','cancelled') LIMIT 1),credit_target);
                        END IF;
                        SET expected_invoice=NULL;
                        SELECT inv.id INTO expected_invoice FROM invoices inv
                            WHERE inv.subscriber_id=p_subscriber AND inv.deleted_at IS NULL
                                AND inv.status NOT IN ('draft','cancelled')
                                AND inv.total_amount*100>COALESCE((SELECT SUM(a.amount_minor) FROM payment_allocations a
                                    WHERE a.revision_id=new_revision_id AND a.invoice_id=inv.id),0)
                            ORDER BY CASE WHEN inv.id=credit_target THEN 0 ELSE 1 END,inv.bill_date,inv.id
                            LIMIT 1;
                        IF expected_invoice IS NULL THEN
                            SET invoice_remaining=credit_remaining;
                        ELSE
                            SELECT inv.total_amount*100-COALESCE((SELECT SUM(a.amount_minor) FROM payment_allocations a
                                    WHERE a.revision_id=new_revision_id AND a.invoice_id=inv.id),0)
                                INTO invoice_remaining FROM invoices inv WHERE inv.id=expected_invoice;
                        END IF;
                        IF NOT (invoice_id_value<=>expected_invoice)
                            OR amount_value<>LEAST(credit_remaining,invoice_remaining) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation deterministic order mismatch';
                        END IF;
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
                    -- A release is never increased by an allocation change.
                    -- Append its exact conservative reduction in the SAME
                    -- transaction as the new immutable allocation revision.
                    restore_loop: LOOP
                        SELECT MIN(j.id) INTO next_anchor
                            FROM held_cash_release_journal j
                            JOIN treasury_held_cash_credits c ON c.id=j.credit_id
                            WHERE c.subscriber_id=p_subscriber AND j.id>anchor_id_value
                                AND NOT EXISTS (SELECT 1 FROM held_cash_release_journal n
                                    WHERE n.credit_id=j.credit_id AND n.id>j.id);
                        IF next_anchor IS NULL THEN LEAVE restore_loop; END IF;
                        SET anchor_id_value=next_anchor;
                        SELECT credit_id,revision_id,after_minor INTO anchor_credit,anchor_revision,anchor_after
                            FROM held_cash_release_journal WHERE id=anchor_id_value FOR UPDATE;
                        IF anchor_revision>=new_revision_id OR anchor_after<0
                            OR NOT EXISTS (SELECT 1 FROM payment_allocation_revisions r
                                WHERE r.id=anchor_revision AND r.subscriber_id=p_subscriber FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release restoration anchor invalid';
                        END IF;
                        SELECT LEAST(anchor_after,COALESCE(MIN(after_minor),anchor_after)) INTO previous_after
                            FROM held_cash_shadow_reinstatements WHERE journal_id=anchor_id_value FOR UPDATE;
                        -- A missing older reduction must not be repaired by
                        -- appending a new one. The existing PHP verifier also
                        -- checks each historical event and its exact hash.
                        SELECT LEAST(anchor_after,COALESCE(MIN(
                            (SELECT COALESCE(SUM(a.amount_minor),0) FROM payment_allocations a
                                WHERE a.revision_id=r.id AND a.held_cash_credit_id=anchor_credit AND a.invoice_id IS NOT NULL)
                            ),anchor_after)) INTO historical_min
                            FROM payment_allocation_revisions r WHERE r.subscriber_id=p_subscriber
                                AND r.id>anchor_revision AND r.id<new_revision_id;
                        IF previous_after<>historical_min
                            OR EXISTS (SELECT 1 FROM held_cash_shadow_reinstatements e
                                WHERE e.journal_id=anchor_id_value AND
                                    (e.revision_id<=anchor_revision OR e.revision_id>=new_revision_id
                                        OR e.after_minor<0 OR e.after_minor>=e.before_minor
                                        OR e.after_minor<>LEAST(e.before_minor,e.applied_minor))
                                FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held release restoration history invalid';
                        END IF;
                        SELECT COALESCE(SUM(amount_minor),0) INTO current_applied
                            FROM payment_allocations WHERE revision_id=new_revision_id
                                AND held_cash_credit_id=anchor_credit AND invoice_id IS NOT NULL;
                        IF current_applied<previous_after THEN
                            INSERT INTO held_cash_shadow_reinstatements
                                (journal_id,revision_id,allocation_hash,before_minor,applied_minor,after_minor)
                            VALUES (anchor_id_value,new_revision_id,SHA2(p_payload,256),
                                previous_after,current_applied,current_applied);
                        END IF;
                    END LOOP;
                    RELEASE SAVEPOINT water_allocation_snapshot;
                    SELECT new_revision_id AS id;
                END;
            END");
        DB::unprepared('CREATE PROCEDURE '.self::NAME.'(
            IN p_subscriber BIGINT UNSIGNED, IN p_period BIGINT UNSIGNED,
            IN p_payload LONGTEXT, IN p_created DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                CALL financial_persist_allocation_snapshot(p_subscriber,p_period,p_payload,p_created,TRUE);
            END');
    }

    /** Internal read-only SQL planner. The runtime has no direct EXECUTE
     * grant on this helper. Produce PHP-compatible canonical bytes so the
     * atomic receipt executor can derive rather than accept allocation rows. */
    private function installReceiptPlanner(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE PROCEDURE financial_derive_receipt_allocation(
                IN p_subscriber BIGINT UNSIGNED, OUT p_payload LONGTEXT)
            READS SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE finished BOOLEAN DEFAULT FALSE;
                DECLARE source_kind INT;
                DECLARE source_id BIGINT UNSIGNED;
                DECLARE source_minor DECIMAL(65,0);
                DECLARE remaining_minor DECIMAL(65,0);
                DECLARE target_invoice BIGINT UNSIGNED;
                DECLARE selected_invoice BIGINT UNSIGNED;
                DECLARE capacity_minor DECIMAL(65,0);
                DECLARE paid_minor DECIMAL(65,0);
                DECLARE applied_minor DECIMAL(65,0);
                DECLARE total_available DECIMAL(65,0) DEFAULT 0;
                DECLARE total_allocated DECIMAL(65,0) DEFAULT 0;
                DECLARE total_unallocated DECIMAL(65,0) DEFAULT 0;
                DECLARE paid JSON;
                DECLARE paid_path VARCHAR(100);
                DECLARE members LONGTEXT DEFAULT '';
                DECLARE prefix_text LONGTEXT;
                DECLARE credits CURSOR FOR
                    SELECT kind, id, minor, target FROM (
                        SELECT 0 AS kind,p.id,p.amount*100-COALESCE((SELECT SUM(r.amount*100)
                            FROM payment_refunds r WHERE r.payment_id=p.id AND r.subscriber_id=p_subscriber),0) AS minor,
                            p.invoice_id AS target,CAST(p.payment_date AS DATETIME) AS credit_date
                        FROM payments p WHERE p.subscriber_id=p_subscriber AND p.deleted_at IS NULL AND p.voided_at IS NULL
                            AND NOT EXISTS (SELECT 1 FROM payment_account_transfers tr WHERE tr.payment_id=p.id)
                        UNION ALL
                        SELECT 1,tr.id,tr.amount*100,NULL,tr.created_at
                            FROM payment_account_transfers tr WHERE tr.to_subscriber_id=p_subscriber
                        UNION ALL
                        SELECT 2,h.id,h.amount*100,NULL,CAST(h.effective_on AS DATETIME)
                            FROM treasury_held_cash_credits h WHERE h.subscriber_id=p_subscriber
                    ) AS sources ORDER BY credit_date,kind,id;
                DECLARE CONTINUE HANDLER FOR NOT FOUND SET finished=TRUE;
                SET paid=JSON_OBJECT();
                OPEN credits;
                credit_loop: LOOP
                    FETCH credits INTO source_kind,source_id,source_minor,target_invoice;
                    IF finished THEN LEAVE credit_loop; END IF;
                    IF source_minor<0 OR (source_kind<>0 AND source_minor=0)
                        OR source_minor>9223372036854775807 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt allocation source amount invalid';
                    END IF;
                    SET total_available=total_available+source_minor;
                    IF total_available>9223372036854775807 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt allocation amount overflow';
                    END IF;
                    IF target_invoice IS NOT NULL THEN
                        SET target_invoice=COALESCE((SELECT h.replacement_invoice_id
                            FROM historical_invoice_corrections h JOIN invoices inv ON inv.id=h.replacement_invoice_id
                            WHERE h.original_invoice_id=target_invoice AND inv.subscriber_id=p_subscriber
                            AND inv.deleted_at IS NULL AND inv.status NOT IN ('draft','cancelled') LIMIT 1),target_invoice);
                    END IF;
                    SET remaining_minor=source_minor;
                    SET prefix_text=CONCAT('{"payment_id":',IF(source_kind=0,CAST(source_id AS CHAR),'null'),
                        ',"account_transfer_id":',IF(source_kind=1,CAST(source_id AS CHAR),'null'),
                        IF(source_kind=2,CONCAT(',"held_cash_credit_id":',source_id),''));
                    WHILE remaining_minor>0 DO
                        SET selected_invoice=(SELECT inv.id FROM invoices inv WHERE inv.subscriber_id=p_subscriber
                            AND inv.deleted_at IS NULL AND inv.status NOT IN ('draft','cancelled')
                            AND inv.total_amount*100>COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(paid,
                                CONCAT('$."',inv.id,'"'))) AS DECIMAL(65,0)),0)
                            ORDER BY CASE WHEN inv.id=target_invoice THEN 0 ELSE 1 END,inv.bill_date,inv.id LIMIT 1);
                        IF selected_invoice IS NULL THEN
                            SET applied_minor=remaining_minor;
                            SET total_unallocated=total_unallocated+applied_minor;
                        ELSE
                            SET paid_path=CONCAT('$."',selected_invoice,'"');
                            SET paid_minor=COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(paid,paid_path)) AS DECIMAL(65,0)),0);
                            SET capacity_minor=(SELECT total_amount*100 FROM invoices WHERE id=selected_invoice)-paid_minor;
                            SET applied_minor=LEAST(remaining_minor,capacity_minor);
                            IF applied_minor<=0 THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt allocation capacity invalid';
                            END IF;
                            SET paid=JSON_SET(paid,paid_path,paid_minor+applied_minor);
                            SET total_allocated=total_allocated+applied_minor;
                        END IF;
                        SET members=CONCAT(members,IF(members='','',','),prefix_text,
                            ',"invoice_id":',COALESCE(CAST(selected_invoice AS CHAR),'null'),
                            ',"amount_minor":',CAST(applied_minor AS CHAR),'}');
                        IF members IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt allocation payload overflow';
                        END IF;
                        SET remaining_minor=remaining_minor-applied_minor;
                    END WHILE;
                END LOOP;
                CLOSE credits;
                IF total_available<>total_allocated+total_unallocated THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt allocation conservation invalid';
                END IF;
                SET p_payload=CONCAT('[',p_subscriber,',',total_available,',',total_allocated,',',
                    total_unallocated,',[',members,']]');
            END
            SQL);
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
