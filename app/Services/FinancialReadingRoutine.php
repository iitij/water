<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\Reading;
use App\Models\User;
use App\Support\ReadingQuantity;
use Illuminate\Support\Facades\DB;

/** Separate physical observation recording from financial link transitions.
 * Only the latter requires a financial posting gate. Parent writers retain
 * audit, registry, actor authentication and transaction-wide verification. */
final class FinancialReadingRoutine
{
    public const RECORD = 'financial_record_observation';
    public const LINK = 'financial_link_invoice_observations';
    public const IMAGE = 'financial_attach_observation_image';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Observation routines require candidate MySQL.');
        }
        $authority = <<<'SQL'
            (EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                    JOIN permissions q ON q.id = rp.permission_id WHERE m.model_id = p_actor
                    AND HEX(m.model_type) = '__USER_TYPE__' AND BINARY q.name = BINARY 'Create:Reading'
                    AND BINARY q.guard_name = BINARY 'web' FOR UPDATE)
                OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id = m.permission_id
                    WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                    AND BINARY q.name = BINARY 'Create:Reading' AND BINARY q.guard_name = BINARY 'web' FOR UPDATE))
            SQL;
        $record = <<<'SQL'
            (IN p_meter BIGINT UNSIGNED, IN p_actor BIGINT UNSIGNED, IN p_date DATE, IN p_observed DATE,
             IN p_current BIGINT, IN p_start DATE, IN p_end DATE, IN p_submitted_start DATE,
             IN p_submitted_end DATE, IN p_uuid CHAR(36), IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE subscriber_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE initial_value DECIMAL(12,2);
                DECLARE previous_value DECIMAL(12,2);
                DECLARE anchor_value DATE;
                DECLARE last_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE observed_id BIGINT UNSIGNED;
                SAVEPOINT water_observation;
                ROLLBACK TO SAVEPOINT water_observation;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_observation;
                        RELEASE SAVEPOINT water_observation;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_meter > 0 AND p_actor > 0 AND p_date IS NOT NULL AND p_observed IS NOT NULL
                        AND p_recorded IS NOT NULL AND p_observed <= DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND p_current BETWEEN 0 AND 999999999999 AND p_end = p_observed AND p_start < p_end
                        AND REGEXP_LIKE(p_uuid, '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$','c'), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation request invalid';
                    END IF;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT m.subscriber_id, m.initial_reading, DATE(COALESCE(m.installed_at, s.subscription_start_date))
                        INTO subscriber_value, initial_value, anchor_value FROM meters m JOIN subscribers s ON s.id = m.subscriber_id
                        WHERE m.id = p_meter AND m.removed_at IS NULL AND m.deleted_at IS NULL AND s.deleted_at IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR subscriber_value IS NULL
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT __AUTHORITY__
                        OR EXISTS (SELECT 1 FROM readings WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation identity invalid';
                    END IF;
                    SET previous_value = initial_value;
                    SELECT id, current_reading, DATE(COALESCE(actual_reading_date, reading_date))
                        INTO last_id, previous_value, anchor_value FROM readings
                        WHERE meter_id = p_meter AND deleted_at IS NULL
                        ORDER BY COALESCE(actual_reading_date, reading_date) DESC, id DESC LIMIT 1 FOR UPDATE;
                    IF NOT COALESCE(anchor_value = p_start AND previous_value >= 0 AND p_current >= previous_value * 100, 0)
                        OR (last_id IS NOT NULL AND EXISTS (SELECT 1 FROM readings WHERE meter_id = p_meter
                            AND deleted_at IS NULL AND id <> last_id AND DATE(COALESCE(actual_reading_date, reading_date)) = anchor_value FOR UPDATE))
                        OR EXISTS (SELECT 1 FROM readings WHERE meter_id = p_meter AND deleted_at IS NULL
                            AND period_basis = 'observation' AND period_start < p_end AND period_end > p_start FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation chain invalid';
                    END IF;
                    INSERT INTO readings (meter_id, created_by, reading_date, actual_reading_date, previous_reading,
                        current_reading, consumption_units, period_start, period_end, period_basis,
                        submitted_period_start, submitted_period_end, sync_uuid, is_invoiced, created_at, updated_at)
                    VALUES (p_meter, p_actor, p_date, p_observed, previous_value, p_current / 100.00,
                        p_current / 100.00 - previous_value, p_start, p_end, 'observation',
                        p_submitted_start, p_submitted_end, p_uuid, 0, p_recorded, p_recorded);
                    SET observed_id = LAST_INSERT_ID();
                    RELEASE SAVEPOINT water_observation;
                    SELECT observed_id AS id;
                END;
            END
            SQL;
        $image = <<<'SQL'
            (IN p_id BIGINT UNSIGNED, IN p_actor BIGINT UNSIGNED, IN p_path VARCHAR(255), IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE observed_id BIGINT UNSIGNED DEFAULT NULL;
                SAVEPOINT water_observation_image;
                ROLLBACK TO SAVEPOINT water_observation_image;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_observation_image;
                        RELEASE SAVEPOINT water_observation_image;
                        RESIGNAL;
                    END;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL FOR UPDATE;
                    SELECT id INTO observed_id FROM readings WHERE id = p_id AND created_by = p_actor
                        AND deleted_at IS NULL AND image_path IS NULL AND is_invoiced = 0 AND invoice_id IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR observed_id IS NULL OR p_recorded IS NULL
                        OR NOT COALESCE(REGEXP_LIKE(p_path, '^readings/[A-Za-z0-9_-]+[.](jpg|jpeg|png|webp|gif|bmp)$','i'),0)
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT __AUTHORITY__ THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation image invalid';
                    END IF;
                    UPDATE readings SET image_path = p_path, updated_at = p_recorded WHERE id = p_id;
                    RELEASE SAVEPOINT water_observation_image;
                END;
            END
            SQL;
        $link = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_id BIGINT UNSIGNED, IN p_action VARCHAR(16), IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuer_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE meter_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE subscriber_value BIGINT UNSIGNED;
                DECLARE total_value DECIMAL(12,2);
                DECLARE status_value VARCHAR(32);
                DECLARE bill_value DATE;
                DECLARE void_value DATETIME;
                DECLARE expected_count BIGINT UNSIGNED;
                DECLARE actual_count BIGINT UNSIGNED DEFAULT 0;
                DECLARE last_detail_id BIGINT UNSIGNED DEFAULT 0;
                DECLARE detail_id BIGINT UNSIGNED;
                DECLARE reading_id_value BIGINT UNSIGNED;
                SAVEPOINT water_observation_link;
                ROLLBACK TO SAVEPOINT water_observation_link;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_observation_link;
                        RELEASE SAVEPOINT water_observation_link;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_id > 0 AND p_recorded IS NOT NULL
                        AND BINARY p_action IN (BINARY 'issue', BINARY 'cancel'),0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link request invalid';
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
                    SELECT meter_id, subscriber_id, total_amount, status, bill_date, voided_at
                        INTO meter_value, subscriber_value, total_value, status_value, bill_value, void_value
                        FROM invoices WHERE id = p_id AND deleted_at IS NULL AND retired_meter_id IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL OR meter_value IS NULL
                        OR NOT EXISTS (SELECT 1 FROM meters WHERE id = meter_value AND subscriber_id = subscriber_value
                            AND deleted_at IS NULL AND removed_at IS NULL FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link source invalid';
                    END IF;
                    SELECT COUNT(*) INTO expected_count FROM invoice_tariff_lines WHERE invoice_id = p_id FOR UPDATE;
                    IF expected_count = 0 OR EXISTS (SELECT 1 FROM invoice_tariff_lines l LEFT JOIN readings r ON r.id = l.reading_id
                        WHERE l.invoice_id = p_id AND (r.id IS NULL OR r.deleted_at IS NOT NULL OR r.meter_id <> meter_value
                            OR r.period_start <> l.period_start OR r.period_end <> l.period_end OR r.consumption_units <> l.units) FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link details invalid';
                    END IF;
                    IF BINARY p_action = BINARY 'issue' THEN
                        IF status_value IN ('draft','cancelled') OR bill_value <> DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                            OR EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type) = '__INVOICE_TYPE__'
                                AND reference_id = p_id AND type = 'invoice' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM invoice_tariff_lines l JOIN readings r ON r.id = l.reading_id
                                WHERE l.invoice_id = p_id AND (r.is_invoiced <> 0 OR r.invoice_id IS NOT NULL) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation issue link invalid';
                        END IF;

                    ELSE
                        IF status_value <> 'cancelled' OR void_value IS NULL
                            OR DATE(DATE_ADD(void_value, INTERVAL 3 HOUR)) <> DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                            OR NOT EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type) = '__INVOICE_TYPE__'
                                AND reference_id = p_id AND type = 'invoice_reversal' AND deleted_at IS NULL
                                AND subscriber_id = subscriber_value AND meter_id = meter_value AND amount = total_value FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation cancellation link invalid';
                        END IF;

                    END IF;
                    -- Read detail identities separately. The reading UPDATE
                    -- triggers themselves lock tariff lines; MySQL forbids
                    -- reading those lines in the invoking UPDATE subquery.
                    WHILE actual_count < expected_count DO
                        SET detail_id = NULL;
                        SET reading_id_value = NULL;
                        SELECT id, reading_id INTO detail_id, reading_id_value FROM invoice_tariff_lines
                            WHERE invoice_id = p_id AND id > last_detail_id ORDER BY id LIMIT 1 FOR UPDATE;
                        IF detail_id IS NULL OR reading_id_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link count mismatch';
                        END IF;
                        IF BINARY p_action = BINARY 'issue' THEN
                            UPDATE readings SET invoice_id = p_id, is_invoiced = 1, updated_at = p_recorded
                                WHERE id = reading_id_value AND meter_id = meter_value AND deleted_at IS NULL
                                AND is_invoiced = 0 AND invoice_id IS NULL;
                        ELSE
                            UPDATE readings SET invoice_id = NULL, is_invoiced = 0, updated_at = p_recorded
                                WHERE id = reading_id_value AND meter_id = meter_value AND invoice_id = p_id
                                AND is_invoiced = 1 AND deleted_at IS NULL;
                        END IF;
                        IF ROW_COUNT() <> 1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link count mismatch';
                        END IF;
                        SET last_detail_id = detail_id;
                        SET actual_count = actual_count + 1;
                    END WHILE;
                    IF actual_count <> expected_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link count mismatch';
                    END IF;
                    RELEASE SAVEPOINT water_observation_link;
                END;
            END
            SQL;
        foreach ([self::RECORD => $record, self::IMAGE => $image, self::LINK => $link] as $name => $sql) {
            $sql = str_replace('__AUTHORITY__', $authority, $sql);
            DB::unprepared('CREATE PROCEDURE '.$name.strtr($sql, [
                '__USER_TYPE__' => strtoupper(bin2hex(User::class)), '__INVOICE_TYPE__' => strtoupper(bin2hex(Invoice::class)),
            ]));
        }
    }

    public function record(array $data, User $actor): Reading
    {
        if (DB::transactionLevel() < 1 || config('database.financial_http_write_worker') !== true
            || (int) request()->user()?->id !== (int) $actor->id || $actor->isDisabled()) {
            throw new \DomainException('observation_actor_invalid');
        }
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless(! $actor->isDisabled() && ($actor->hasRole('super_admin') || $actor->can('Create:Reading')), 403);
        $current = ReadingQuantity::validated($data['current_reading'], 'current_reading');
        $previous = ReadingQuantity::validated($data['previous_reading'], 'previous_reading');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::RECORD.'(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$data['meter_id'], $actor->id, $data['reading_date'], $data['actual_reading_date'],
                $current, $data['period_start'], $data['period_end'], $data['submitted_period_start'],
                $data['submitted_period_end'], $data['sync_uuid'], now()->utc()->format('Y-m-d H:i:s')]);
            $id = (int) $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        $actual = Reading::query()->findOrFail($id);
        if ((int) $actual->created_by !== (int) $actor->id || (int) $actual->meter_id !== (int) $data['meter_id']
            || $actual->sync_uuid !== $data['sync_uuid'] || $actual->is_invoiced || $actual->invoice_id !== null
            || $actual->period_basis !== 'observation'
            || ReadingQuantity::hundredths($actual->previous_reading) !== $previous
            || ReadingQuantity::hundredths($actual->current_reading) !== $current
            || ReadingQuantity::hundredths($actual->consumption_units) !== $current - $previous) {
            throw new \DomainException('observation_result_mismatch');
        }
        return $actual;
    }

    public function image(Reading $reading, User $actor, string $path): void
    {
        if (DB::transactionLevel() < 1 || config('database.financial_http_write_worker') !== true
            || (int) request()->user()?->id !== (int) $actor->id) {
            throw new \DomainException('observation_actor_invalid');
        }
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::IMAGE.'(?, ?, ?, ?)');
        try {
            $statement->execute([$reading->id, $actor->id, $path, now()->utc()->format('Y-m-d H:i:s')]);
        } finally {
            $statement->closeCursor();
        }
        $reading->refresh();
        if ($reading->image_path !== $path) throw new \DomainException('observation_image_mismatch');
    }

    public function link(Invoice $invoice, GatedInvoiceTransferWriter $writer, string $action, array $readingIds): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if (! match ($action) {
            'issue' => $writer->allowsIssue((int) $invoice->subscriber_id, (int) $invoice->meter_id),
            'cancel' => $writer->allowsCancellation((int) $invoice->id, (int) $invoice->voided_by),
            default => false,
        }) throw new \DomainException('observation_link_writer_invalid');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::LINK.'(?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $invoice->id, $action, now()->utc()->format('Y-m-d H:i:s')]);
        } finally {
            $statement->closeCursor();
        }
        $rows = Reading::query()->whereIn('id', $readingIds)->lockForUpdate()->get();
        if ($rows->count() !== count($readingIds)) throw new \DomainException('observation_link_mismatch');
        foreach ($rows as $row) {
            if ($action === 'issue' ? (! $row->is_invoiced || (int) $row->invoice_id !== (int) $invoice->id)
                : ($row->is_invoiced || $row->invoice_id !== null)) throw new \DomainException('observation_link_mismatch');
        }
    }
}
