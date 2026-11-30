<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/** Restricted invoice lifecycle. The paid amount comes from the latest
 * immutable allocation revision; status is derived rather than supplied.
 * Cancellation requires the original registered debit and matching reversal.
 * The parent writer still owns authorization, audit, allocation replay,
 * observation links and registry verification in its gate-first transaction. */
final class FinancialInvoiceProjectionRoutine
{
    public const NAME = 'financial_transition_invoice';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Invoice transition requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_id BIGINT UNSIGNED, IN p_action VARCHAR(16),
             IN p_actor BIGINT UNSIGNED, IN p_reason TEXT, IN p_day DATE, IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER main: BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuer_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE subscriber_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE meter_value BIGINT UNSIGNED;
                DECLARE retired_value BIGINT UNSIGNED;
                DECLARE bill_value DATE;
                DECLARE total_value DECIMAL(12,2);
                DECLARE paid_value DECIMAL(12,2);
                DECLARE status_value VARCHAR(32);
                DECLARE derived_paid DECIMAL(65,2);
                DECLARE derived_status VARCHAR(32);
                DECLARE revision_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE latest_value BIGINT UNSIGNED;
                DECLARE grace_value TEXT DEFAULT '14';
                DECLARE grace_days INT;
                DECLARE strict_value TEXT DEFAULT '0';
                DECLARE proof_value JSON DEFAULT NULL;
                DECLARE selected_value JSON DEFAULT NULL;
                DECLARE uuid_value VARCHAR(36) DEFAULT NULL;
                DECLARE selected_count INT DEFAULT 0;
                SAVEPOINT water_invoice_transition;
                ROLLBACK TO SAVEPOINT water_invoice_transition;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_invoice_transition;
                        RELEASE SAVEPOINT water_invoice_transition;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_id > 0 AND p_day IS NOT NULL AND p_recorded IS NOT NULL
                        AND p_day IN (DATE(p_recorded), DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)))
                        AND BINARY p_action IN (BINARY 'allocation', BINARY 'status', BINARY 'cancel', BINARY 'prove_issue'), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice transition request invalid';
                    END IF;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO period_value FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)) >= start_on
                        AND DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)) < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuer_value FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    SELECT subscriber_id, meter_id, retired_meter_id, bill_date, total_amount, amount_paid, status
                        INTO subscriber_value, meter_value, retired_value, bill_value, total_value, paid_value, status_value
                        FROM invoices WHERE id = p_id AND deleted_at IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL OR subscriber_value IS NULL
                        OR status_value IN ('draft','cancelled') OR total_value < 0
                        OR paid_value < 0 OR paid_value > total_value
                        OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id = subscriber_value AND deleted_at IS NULL FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice transition source invalid';
                    END IF;
                    IF BINARY p_action = BINARY 'prove_issue' THEN
                        IF NOT COALESCE(p_actor>0 AND JSON_VALID(p_reason),0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT (EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                                WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                AND BINARY r.name=BINARY 'super_admin' AND BINARY r.guard_name=BINARY 'web')
                                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                                    JOIN permissions q ON q.id=rp.permission_id WHERE m.model_id=p_actor
                                    AND HEX(m.model_type)='__USER_TYPE__' AND BINARY q.name=BINARY 'Create:Invoice' AND q.guard_name='web')
                                OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id=m.permission_id
                                    WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'
                                    AND BINARY q.name=BINARY 'Create:Invoice' AND q.guard_name='web')) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issue proof authority invalid';
                        END IF;
                        SET uuid_value=JSON_UNQUOTE(JSON_EXTRACT(p_reason,'$.operation_uuid'));
                        SET selected_value=JSON_EXTRACT(p_reason,'$.selected_reading_ids');
                        IF NOT COALESCE(JSON_LENGTH(p_reason)=2 AND REGEXP_LIKE(uuid_value,
                            '^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                            AND JSON_TYPE(selected_value) IN ('NULL','ARRAY'),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issue proof input invalid';
                        END IF;
                        IF JSON_TYPE(selected_value)='ARRAY' THEN
                            SELECT COUNT(*) INTO selected_count FROM readings r
                                WHERE r.invoice_id=p_id AND r.meter_id=meter_value
                                AND r.is_invoiced=1 AND r.deleted_at IS NULL
                                AND JSON_CONTAINS(selected_value, CAST(r.id AS JSON), '
                            IF selected_count=0 OR selected_count<>JSON_LENGTH(selected_value) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issue proof readings invalid';
                            END IF;
                        END IF;
                        SELECT JSON_OBJECT('operation_uuid',o.operation_uuid,'subscriber_id',i.subscriber_id,
                            'meter_id',i.meter_id,'notes',i.notes,'selected_reading_ids',selected_value)
                            INTO proof_value FROM invoices i JOIN transactions t ON t.reference_id=i.id
                                AND HEX(t.reference_type)='__INVOICE_TYPE__' AND t.type='invoice'
                                AND t.subscriber_id=i.subscriber_id AND t.meter_id=i.meter_id
                                AND t.amount=-i.total_amount AND t.deleted_at IS NULL
                            JOIN financial_posting_operations o ON o.operation_uuid=uuid_value AND o.scope_key='water'
                                AND o.period_id=p_period AND o.effective_on=i.bill_date
                            JOIN financial_posting_events e ON e.operation_uuid=o.operation_uuid
                                AND e.scope_key='water' AND e.source_type='ledger_transaction' AND e.leg='subscriber'
                                AND e.source_id=CAST(t.id AS CHAR) AND e.amount_minor=-i.total_amount*100
                            WHERE i.id=p_id AND i.bill_date=p_day AND i.invoice_type='meter'
                                AND EXISTS (SELECT 1 FROM readings r WHERE r.invoice_id=i.id AND r.meter_id=i.meter_id
                                    AND r.is_invoiced=1 AND r.deleted_at IS NULL FOR UPDATE)
                                AND NOT EXISTS (SELECT 1 FROM financial_posting_events x
                                    WHERE x.operation_uuid=o.operation_uuid AND x.id<>e.id)
                                AND NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.invoice_issued'
                                    AND a.entity_id=CAST(i.id AS CHAR) AND HEX(a.entity_type)='__INVOICE_TYPE__') FOR UPDATE;
                        IF proof_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issue proof source invalid';
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.invoice_issued',CONVERT(UNHEX('__INVOICE_TYPE__') USING utf8mb4),
                            CAST(p_id AS CHAR),proof_value,'internal',p_recorded,p_recorded,p_recorded);
                        RELEASE SAVEPOINT water_invoice_transition;
                        LEAVE main;
                    ELSEIF BINARY p_action = BINARY 'cancel' THEN
                        IF retired_value IS NOT NULL OR NOT COALESCE(p_actor > 0 AND CHAR_LENGTH(TRIM(p_reason)) BETWEEN 10 AND 1000, 0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT (EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                                    JOIN permissions q ON q.id = rp.permission_id WHERE m.model_id = p_actor
                                    AND HEX(m.model_type) = '__USER_TYPE__' AND BINARY q.name = BINARY 'Delete:Invoice'
                                    AND BINARY q.guard_name = BINARY 'web' FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id = m.permission_id
                                    WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                    AND BINARY q.name = BINARY 'Delete:Invoice' AND BINARY q.guard_name = BINARY 'web' FOR UPDATE))
                            OR NOT EXISTS (SELECT 1 FROM transactions t JOIN financial_posting_events e
                                ON e.source_type = 'ledger_transaction' AND e.leg = 'subscriber' AND e.scope_key = 'water'
                                AND BINARY e.source_id = BINARY CAST(t.id AS CHAR)
                                WHERE HEX(t.reference_type) = '__INVOICE_TYPE__' AND t.reference_id = p_id
                                AND t.type = 'invoice' AND t.deleted_at IS NULL AND t.subscriber_id = subscriber_value
                                AND t.meter_id <=> meter_value AND t.amount = -total_value AND e.amount_minor = -total_value * 100 FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM transactions t WHERE HEX(t.reference_type) = '__INVOICE_TYPE__'
                                AND t.reference_id = p_id AND t.type = 'invoice_reversal' AND t.deleted_at IS NULL
                                AND t.subscriber_id = subscriber_value AND t.meter_id <=> meter_value AND t.amount = total_value
                                AND DATE(DATE_ADD(t.created_at, INTERVAL 3 HOUR)) = DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice cancellation evidence invalid';
                        END IF;
                        SELECT COALESCE((SELECT JSON_ARRAYAGG(r.id) OVER (ORDER BY r.id
                            ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)
                            FROM readings r WHERE r.invoice_id=p_id AND r.deleted_at IS NULL LIMIT 1),JSON_ARRAY())
                            INTO selected_value;
                        SELECT COALESCE((SELECT JSON_ARRAYAGG(JSON_OBJECT(
                            'id',r.id,'meter_id',r.meter_id,'retired_meter_id',r.retired_meter_id,'retired_meter_code',r.retired_meter_code,
                            'reading_date',CONCAT(CAST(r.reading_date AS CHAR),'T00:00:00.000000Z'),
                            'actual_reading_date',CONCAT(CAST(r.actual_reading_date AS CHAR),'T00:00:00.000000Z'),
                            'previous_reading',CAST(r.previous_reading AS CHAR),'current_reading',CAST(r.current_reading AS CHAR),
                            'consumption_units',CAST(r.consumption_units AS CHAR),
                            'is_invoiced',JSON_EXTRACT(IF(r.is_invoiced=1,'true','false'),'$'),'invoice_id',r.invoice_id,
                            'created_by',r.created_by,'period_start',CAST(r.period_start AS CHAR),'period_end',CAST(r.period_end AS CHAR),
                            'period_basis',r.period_basis,'submitted_period_start',CAST(r.submitted_period_start AS CHAR),
                            'submitted_period_end',CAST(r.submitted_period_end AS CHAR),'sync_uuid',r.sync_uuid,'image_path',r.image_path,
                            'created_at',DATE_FORMAT(r.created_at,'%Y-%m-%dT%H:%i:%s.000000Z'),
                            'updated_at',DATE_FORMAT(r.updated_at,'%Y-%m-%dT%H:%i:%s.000000Z'),'deleted_at',NULL))
                            OVER (ORDER BY r.id ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)
                            FROM readings r WHERE r.invoice_id=p_id AND r.deleted_at IS NULL LIMIT 1),JSON_ARRAY())
                            INTO proof_value;
                        SET proof_value=JSON_OBJECT('status',status_value,'amount_paid',CAST(paid_value AS CHAR),
                            'total_amount',CAST(total_value AS CHAR),'reading_ids',selected_value,'readings',proof_value);
                        UPDATE invoices SET status = 'cancelled', amount_paid = 0, voided_at = p_recorded,
                            void_reason = p_reason, voided_by = p_actor, updated_at = p_recorded WHERE id = p_id;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'invoice.cancelled',CONVERT(UNHEX('__INVOICE_TYPE__') USING utf8mb4),CAST(p_id AS CHAR),
                            proof_value,JSON_OBJECT('status','cancelled','reason',p_reason),'internal',p_recorded,p_recorded,p_recorded);
                    ELSE
                        IF p_actor IS NOT NULL OR p_reason IS NOT NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice projection request invalid';
                        END IF;
                        SELECT id INTO revision_value FROM payment_allocation_revisions WHERE subscriber_id = subscriber_value
                            ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                        IF revision_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice allocation revision missing';
                        END IF;
                        SELECT COALESCE(SUM(amount_minor), 0) / 100.00 INTO derived_paid FROM payment_allocations
                            WHERE revision_id = revision_value AND invoice_id = p_id FOR UPDATE;
                        IF derived_paid < 0 OR derived_paid > total_value THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice allocation invalid';
                        END IF;
                        IF BINARY p_action = BINARY 'allocation' THEN
                            UPDATE invoices SET amount_paid = derived_paid, updated_at = p_recorded WHERE id = p_id;
                        ELSE
                            IF paid_value <> derived_paid THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice allocation not applied';
                            END IF;
                            SELECT value INTO grace_value FROM settings WHERE BINARY __KEY__ = BINARY 'grace_period' FOR UPDATE;
                            SELECT value INTO strict_value FROM settings WHERE BINARY __KEY__ = BINARY 'strict_overdue_on_new_invoice' FOR UPDATE;
                            IF NOT COALESCE(REGEXP_LIKE(grace_value, '^[+-]?[0-9]{1,10}$','c'), 0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice grace setting invalid';
                            END IF;
                            SET grace_days = GREATEST(0, LEAST(365, CAST(grace_value AS SIGNED)));
                            SELECT MAX(id) INTO latest_value FROM invoices WHERE subscriber_id = subscriber_value
                                AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') FOR UPDATE;
                            SET derived_status = CASE
                                WHEN paid_value = total_value THEN 'paid'
                                WHEN (BINARY strict_value = BINARY '1' AND latest_value <> p_id)
                                    OR (bill_value IS NOT NULL AND p_day > DATE_ADD(bill_value, INTERVAL grace_days DAY)) THEN 'overdue'
                                WHEN paid_value > 0 THEN 'partially_paid'
                                ELSE 'issued' END;
                            UPDATE invoices SET status = derived_status, updated_at = p_recorded WHERE id = p_id;
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_invoice_transition;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, [
            '__USER_TYPE__' => strtoupper(bin2hex(\App\Models\User::class)),
            '__INVOICE_TYPE__' => strtoupper(bin2hex(Invoice::class)), '__KEY__' => chr(96).'key'.chr(96),
        ]));
    }

    public function proveIssue(Invoice $invoice, int $actor, string $uuid, ?array $selected): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $invoice->id, 'prove_issue', $actor,
                json_encode(['operation_uuid'=>$uuid,'selected_reading_ids'=>$selected], JSON_THROW_ON_ERROR),
                $context['effective_on'], now()->utc()->format('Y-m-d H:i:s')]);
        } finally {
            $statement->closeCursor();
        }
    }

    public function allocation(Invoice $invoice): void
    {
        $this->apply($invoice, 'allocation');
    }

    public function status(Invoice $invoice): void
    {
        $this->apply($invoice, 'status');
    }

    public function cancel(Invoice $invoice, GatedInvoiceTransferWriter $writer): void
    {
        if (! $writer->allowsCancellation((int) $invoice->id, (int) $invoice->voided_by)) {
            throw new \DomainException('gated_invoice_writer_required');
        }
        $this->apply($invoice, 'cancel');
    }

    private function apply(Invoice $invoice, string $action): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $stamp = $action === 'cancel' ? $invoice->getAttributes()['voided_at'] : now()->utc()->format('Y-m-d H:i:s');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $invoice->id, $action,
                $action === 'cancel' ? $invoice->voided_by : null,
                $action === 'cancel' ? $invoice->void_reason : null,
                today()->toDateString(), $stamp]);
        } finally {
            $statement->closeCursor();
        }
        $actual = Invoice::query()->findOrFail($invoice->id);
        foreach ($invoice->getDirty() as $key => $value) {
            if ($key === 'updated_at') continue;
            $stored = $actual->getAttributes()[$key] ?? null;
            $matches = match ($key) {
                // Compare persisted cents to the requested dirty value, not the
                // model's pre-transition raw original (which is intentionally unchanged).
                'amount_paid' => \App\Support\AccountMoney::stored($actual, 'amount_paid')
                    === \App\Support\MoneyBoundary::readDecimal($value, \App\Support\DecimalDomain::D12,
                        $invoice->getConnection()->getDriverName(), signed: true),
                'voided_by' => (int) $stored === (int) $value,
                default => $stored === $value,
            };
            if (! $matches) throw new \DomainException('invoice_projection_result_mismatch');
        }
        $invoice->setRawAttributes($actual->getAttributes(), true);
    }
}
)=1 FOR UPDATE;
                            IF selected_count=0 OR selected_count<>JSON_LENGTH(selected_value) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issue proof readings invalid';
                            END IF;
                        END IF;
                        SELECT JSON_OBJECT('operation_uuid',o.operation_uuid,'subscriber_id',i.subscriber_id,
                            'meter_id',i.meter_id,'notes',i.notes,'selected_reading_ids',selected_value)
                            INTO proof_value FROM invoices i JOIN transactions t ON t.reference_id=i.id
                                AND HEX(t.reference_type)='__INVOICE_TYPE__' AND t.type='invoice'
                                AND t.subscriber_id=i.subscriber_id AND t.meter_id=i.meter_id
                                AND t.amount=-i.total_amount AND t.deleted_at IS NULL
                            JOIN financial_posting_operations o ON o.operation_uuid=uuid_value AND o.scope_key='water'
                                AND o.period_id=p_period AND o.effective_on=i.bill_date
                            JOIN financial_posting_events e ON e.operation_uuid=o.operation_uuid
                                AND e.scope_key='water' AND e.source_type='ledger_transaction' AND e.leg='subscriber'
                                AND e.source_id=CAST(t.id AS CHAR) AND e.amount_minor=-i.total_amount*100
                            WHERE i.id=p_id AND i.bill_date=p_day AND i.invoice_type='meter'
                                AND EXISTS (SELECT 1 FROM readings r WHERE r.invoice_id=i.id AND r.meter_id=i.meter_id
                                    AND r.is_invoiced=1 AND r.deleted_at IS NULL FOR UPDATE)
                                AND NOT EXISTS (SELECT 1 FROM financial_posting_events x
                                    WHERE x.operation_uuid=o.operation_uuid AND x.id<>e.id)
                                AND NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.event='financial.invoice_issued'
                                    AND a.entity_id=CAST(i.id AS CHAR) AND HEX(a.entity_type)='__INVOICE_TYPE__') FOR UPDATE;
                        IF proof_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issue proof source invalid';
                        END IF;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.invoice_issued',CONVERT(UNHEX('__INVOICE_TYPE__') USING utf8mb4),
                            CAST(p_id AS CHAR),proof_value,'internal',p_recorded,p_recorded,p_recorded);
                        RELEASE SAVEPOINT water_invoice_transition;
                        LEAVE main;
                    ELSEIF BINARY p_action = BINARY 'cancel' THEN
                        IF retired_value IS NOT NULL OR NOT COALESCE(p_actor > 0 AND CHAR_LENGTH(TRIM(p_reason)) BETWEEN 10 AND 1000, 0)
                            OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                            OR NOT (EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                                    JOIN permissions q ON q.id = rp.permission_id WHERE m.model_id = p_actor
                                    AND HEX(m.model_type) = '__USER_TYPE__' AND BINARY q.name = BINARY 'Delete:Invoice'
                                    AND BINARY q.guard_name = BINARY 'web' FOR UPDATE)
                                OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id = m.permission_id
                                    WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                    AND BINARY q.name = BINARY 'Delete:Invoice' AND BINARY q.guard_name = BINARY 'web' FOR UPDATE))
                            OR NOT EXISTS (SELECT 1 FROM transactions t JOIN financial_posting_events e
                                ON e.source_type = 'ledger_transaction' AND e.leg = 'subscriber' AND e.scope_key = 'water'
                                AND BINARY e.source_id = BINARY CAST(t.id AS CHAR)
                                WHERE HEX(t.reference_type) = '__INVOICE_TYPE__' AND t.reference_id = p_id
                                AND t.type = 'invoice' AND t.deleted_at IS NULL AND t.subscriber_id = subscriber_value
                                AND t.meter_id <=> meter_value AND t.amount = -total_value AND e.amount_minor = -total_value * 100 FOR UPDATE)
                            OR NOT EXISTS (SELECT 1 FROM transactions t WHERE HEX(t.reference_type) = '__INVOICE_TYPE__'
                                AND t.reference_id = p_id AND t.type = 'invoice_reversal' AND t.deleted_at IS NULL
                                AND t.subscriber_id = subscriber_value AND t.meter_id <=> meter_value AND t.amount = total_value
                                AND DATE(DATE_ADD(t.created_at, INTERVAL 3 HOUR)) = DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice cancellation evidence invalid';
                        END IF;
                        SELECT COALESCE((SELECT JSON_ARRAYAGG(r.id) OVER (ORDER BY r.id
                            ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)
                            FROM readings r WHERE r.invoice_id=p_id AND r.deleted_at IS NULL LIMIT 1),JSON_ARRAY())
                            INTO selected_value;
                        SELECT COALESCE((SELECT JSON_ARRAYAGG(JSON_OBJECT(
                            'id',r.id,'meter_id',r.meter_id,'retired_meter_id',r.retired_meter_id,'retired_meter_code',r.retired_meter_code,
                            'reading_date',CONCAT(CAST(r.reading_date AS CHAR),'T00:00:00.000000Z'),
                            'actual_reading_date',CONCAT(CAST(r.actual_reading_date AS CHAR),'T00:00:00.000000Z'),
                            'previous_reading',CAST(r.previous_reading AS CHAR),'current_reading',CAST(r.current_reading AS CHAR),
                            'consumption_units',CAST(r.consumption_units AS CHAR),
                            'is_invoiced',JSON_EXTRACT(IF(r.is_invoiced=1,'true','false'),'$'),'invoice_id',r.invoice_id,
                            'created_by',r.created_by,'period_start',CAST(r.period_start AS CHAR),'period_end',CAST(r.period_end AS CHAR),
                            'period_basis',r.period_basis,'submitted_period_start',CAST(r.submitted_period_start AS CHAR),
                            'submitted_period_end',CAST(r.submitted_period_end AS CHAR),'sync_uuid',r.sync_uuid,'image_path',r.image_path,
                            'created_at',DATE_FORMAT(r.created_at,'%Y-%m-%dT%H:%i:%s.000000Z'),
                            'updated_at',DATE_FORMAT(r.updated_at,'%Y-%m-%dT%H:%i:%s.000000Z'),'deleted_at',NULL))
                            OVER (ORDER BY r.id ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)
                            FROM readings r WHERE r.invoice_id=p_id AND r.deleted_at IS NULL LIMIT 1),JSON_ARRAY())
                            INTO proof_value;
                        SET proof_value=JSON_OBJECT('status',status_value,'amount_paid',CAST(paid_value AS CHAR),
                            'total_amount',CAST(total_value AS CHAR),'reading_ids',selected_value,'readings',proof_value);
                        UPDATE invoices SET status = 'cancelled', amount_paid = 0, voided_at = p_recorded,
                            void_reason = p_reason, voided_by = p_actor, updated_at = p_recorded WHERE id = p_id;
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'invoice.cancelled',CONVERT(UNHEX('__INVOICE_TYPE__') USING utf8mb4),CAST(p_id AS CHAR),
                            proof_value,JSON_OBJECT('status','cancelled','reason',p_reason),'internal',p_recorded,p_recorded,p_recorded);
                    ELSE
                        IF p_actor IS NOT NULL OR p_reason IS NOT NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice projection request invalid';
                        END IF;
                        SELECT id INTO revision_value FROM payment_allocation_revisions WHERE subscriber_id = subscriber_value
                            ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                        IF revision_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice allocation revision missing';
                        END IF;
                        SELECT COALESCE(SUM(amount_minor), 0) / 100.00 INTO derived_paid FROM payment_allocations
                            WHERE revision_id = revision_value AND invoice_id = p_id FOR UPDATE;
                        IF derived_paid < 0 OR derived_paid > total_value THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice allocation invalid';
                        END IF;
                        IF BINARY p_action = BINARY 'allocation' THEN
                            UPDATE invoices SET amount_paid = derived_paid, updated_at = p_recorded WHERE id = p_id;
                        ELSE
                            IF paid_value <> derived_paid THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice allocation not applied';
                            END IF;
                            SELECT value INTO grace_value FROM settings WHERE BINARY __KEY__ = BINARY 'grace_period' FOR UPDATE;
                            SELECT value INTO strict_value FROM settings WHERE BINARY __KEY__ = BINARY 'strict_overdue_on_new_invoice' FOR UPDATE;
                            IF NOT COALESCE(REGEXP_LIKE(grace_value, '^[+-]?[0-9]{1,10}$','c'), 0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice grace setting invalid';
                            END IF;
                            SET grace_days = GREATEST(0, LEAST(365, CAST(grace_value AS SIGNED)));
                            SELECT MAX(id) INTO latest_value FROM invoices WHERE subscriber_id = subscriber_value
                                AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') FOR UPDATE;
                            SET derived_status = CASE
                                WHEN paid_value = total_value THEN 'paid'
                                WHEN (BINARY strict_value = BINARY '1' AND latest_value <> p_id)
                                    OR (bill_value IS NOT NULL AND p_day > DATE_ADD(bill_value, INTERVAL grace_days DAY)) THEN 'overdue'
                                WHEN paid_value > 0 THEN 'partially_paid'
                                ELSE 'issued' END;
                            UPDATE invoices SET status = derived_status, updated_at = p_recorded WHERE id = p_id;
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_invoice_transition;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, [
            '__USER_TYPE__' => strtoupper(bin2hex(\App\Models\User::class)),
            '__INVOICE_TYPE__' => strtoupper(bin2hex(Invoice::class)), '__KEY__' => chr(96).'key'.chr(96),
        ]));
    }

    public function proveIssue(Invoice $invoice, int $actor, string $uuid, ?array $selected): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $invoice->id, 'prove_issue', $actor,
                json_encode(['operation_uuid'=>$uuid,'selected_reading_ids'=>$selected], JSON_THROW_ON_ERROR),
                $context['effective_on'], now()->utc()->format('Y-m-d H:i:s')]);
        } finally {
            $statement->closeCursor();
        }
    }

    public function allocation(Invoice $invoice): void
    {
        $this->apply($invoice, 'allocation');
    }

    public function status(Invoice $invoice): void
    {
        $this->apply($invoice, 'status');
    }

    public function cancel(Invoice $invoice, GatedInvoiceTransferWriter $writer): void
    {
        if (! $writer->allowsCancellation((int) $invoice->id, (int) $invoice->voided_by)) {
            throw new \DomainException('gated_invoice_writer_required');
        }
        $this->apply($invoice, 'cancel');
    }

    private function apply(Invoice $invoice, string $action): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $stamp = $action === 'cancel' ? $invoice->getAttributes()['voided_at'] : now()->utc()->format('Y-m-d H:i:s');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $invoice->id, $action,
                $action === 'cancel' ? $invoice->voided_by : null,
                $action === 'cancel' ? $invoice->void_reason : null,
                today()->toDateString(), $stamp]);
        } finally {
            $statement->closeCursor();
        }
        $actual = Invoice::query()->findOrFail($invoice->id);
        foreach ($invoice->getDirty() as $key => $value) {
            if ($key === 'updated_at') continue;
            $stored = $actual->getAttributes()[$key] ?? null;
            $matches = match ($key) {
                // Compare persisted cents to the requested dirty value, not the
                // model's pre-transition raw original (which is intentionally unchanged).
                'amount_paid' => \App\Support\AccountMoney::stored($actual, 'amount_paid')
                    === \App\Support\MoneyBoundary::readDecimal($value, \App\Support\DecimalDomain::D12,
                        $invoice->getConnection()->getDriverName(), signed: true),
                'voided_by' => (int) $stored === (int) $value,
                default => $stored === $value,
            };
            if (! $matches) throw new \DomainException('invoice_projection_result_mismatch');
        }
        $invoice->setRawAttributes($actual->getAttributes(), true);
    }
}
