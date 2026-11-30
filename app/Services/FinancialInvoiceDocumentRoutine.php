<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/** Derive a numbered invoice and its immutable details from the complete
 * pending reading set and catalog. The parent transaction retains the
 * observation-chain, allocation, ledger and registry checks.
 * Not independent authorization of the parent operation. */
final class FinancialInvoiceDocumentRoutine
{
    public const NAME = 'financial_issue_invoice_document';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Invoice routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_subscriber BIGINT UNSIGNED, IN p_meter BIGINT UNSIGNED,
             IN p_number VARCHAR(150), IN p_date DATE, IN p_notes TEXT, IN p_readings LONGTEXT,
             IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE catalog_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE count_value BIGINT UNSIGNED;
                DECLARE pending_count BIGINT UNSIGNED;
                DECLARE index_value BIGINT UNSIGNED DEFAULT 0;
                DECLARE read_id BIGINT UNSIGNED;
                DECLARE found_read BIGINT UNSIGNED;
                DECLARE tariff_id_value BIGINT UNSIGNED;
                DECLARE tariff_count BIGINT;
                DECLARE tariff_name_value VARCHAR(255);
                DECLARE start_value DATE;
                DECLARE end_value DATE;
                DECLARE first_date DATE DEFAULT NULL;
                DECLARE last_date DATE DEFAULT NULL;
                DECLARE previous_start DATE DEFAULT NULL;
                DECLARE previous_end DATE DEFAULT NULL;
                DECLARE previous_id BIGINT UNSIGNED DEFAULT 0;
                DECLARE units_value DECIMAL(12,2);
                DECLARE rate_value DECIMAL(10,2);
                DECLARE line_value DECIMAL(65,2);
                DECLARE total_value DECIMAL(65,2) DEFAULT 0;
                DECLARE previous_value DECIMAL(65,2);
                DECLARE credit_value DECIMAL(65,2);
                DECLARE doc_id BIGINT UNSIGNED;
                DECLARE tariff_payload LONGTEXT DEFAULT '[]';
                SAVEPOINT water_invoice_document;
                ROLLBACK TO SAVEPOINT water_invoice_document;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_invoice_document;
                        RELEASE SAVEPOINT water_invoice_document;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_subscriber > 0 AND p_meter > 0 AND p_recorded IS NOT NULL
                        AND p_date = DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND BINARY LEFT(p_number,11) = BINARY CONCAT('INV-', DATE_FORMAT(p_date,'%Y%m'), '-')
                        AND JSON_VALID(p_readings), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice document request invalid';
                    END IF;
                    SET count_value = JSON_LENGTH(p_readings);
                    IF JSON_TYPE(p_readings) <> 'ARRAY' OR count_value < 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice reading selection invalid';
                    END IF;
                    SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO locked_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND p_date >= start_on AND p_date < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuance_id FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF locked_scope IS NULL OR locked_period IS NULL OR issuance_id IS NULL
                        OR NOT EXISTS (SELECT 1 FROM subscribers WHERE id = p_subscriber AND deleted_at IS NULL FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM meters WHERE id = p_meter AND subscriber_id = p_subscriber
                            AND removed_at IS NULL AND deleted_at IS NULL FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice document destination invalid';
                    END IF;
                    SELECT id INTO catalog_id FROM tariff_catalog_locks WHERE id = 1 FOR UPDATE;
                    SELECT COUNT(*) INTO pending_count FROM readings WHERE meter_id = p_meter
                        AND deleted_at IS NULL AND is_invoiced = 0 FOR UPDATE;
                    IF catalog_id IS NULL OR pending_count <> count_value THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice reading selection invalid';
                    END IF;
                    WHILE index_value < count_value DO
                        IF NOT COALESCE(JSON_TYPE(JSON_EXTRACT(p_readings, CONCAT('$[', index_value, ']'))) = 'INTEGER'
                            AND REGEXP_LIKE(JSON_UNQUOTE(JSON_EXTRACT(p_readings, CONCAT('$[', index_value, ']'))), '^[1-9][0-9]{0,18}$', 'c'), 0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice reading selection invalid';
                        END IF;
                        SET read_id = CAST(JSON_UNQUOTE(JSON_EXTRACT(p_readings, CONCAT('$[', index_value, ']'))) AS UNSIGNED);
                        SET found_read = NULL;
                        SELECT id, period_start, period_end, consumption_units INTO found_read, start_value, end_value, units_value
                            FROM readings WHERE id = read_id AND meter_id = p_meter AND deleted_at IS NULL
                            AND is_invoiced = 0 AND invoice_id IS NULL FOR UPDATE;
                        IF found_read IS NULL OR start_value IS NULL OR end_value IS NULL OR start_value >= end_value
                            OR units_value IS NULL OR units_value < 0
                            OR (index_value > 0 AND NOT ((start_value > previous_start)
                                OR (start_value = previous_start AND end_value > previous_end)
                                OR (start_value = previous_start AND end_value = previous_end AND read_id > previous_id))) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice reading selection invalid';
                        END IF;
                        SELECT COUNT(*), MIN(id) INTO tariff_count, tariff_id_value FROM tariffs
                            WHERE deleted_at IS NULL AND is_active = 1
                            AND (start_date IS NULL OR DATE(start_date) < end_value)
                            AND (end_date IS NULL OR DATE(end_date) >= start_value) FOR UPDATE;
                        IF tariff_count <> 1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice tariff coverage invalid';
                        END IF;
                        SET rate_value = NULL;
                        SELECT name, unit_price INTO tariff_name_value, rate_value FROM tariffs WHERE id = tariff_id_value
                            AND (start_date IS NULL OR DATE(start_date) <= start_value)
                            AND (end_date IS NULL OR DATE(end_date) >= DATE_SUB(end_value, INTERVAL 1 DAY)) FOR UPDATE;
                        IF rate_value IS NULL OR rate_value < 0 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice tariff coverage invalid';
                        END IF;
                        SET line_value = ROUND(units_value * rate_value, 2);
                        SET total_value = total_value + line_value;
                        IF line_value < 0 OR total_value > 9999999999.99 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice amount outside storage range';
                        END IF;
                        SET tariff_payload = JSON_ARRAY_APPEND(tariff_payload, '$', JSON_ARRAY(read_id, tariff_id_value, tariff_name_value,
                            CAST(start_value AS CHAR), CAST(end_value AS CHAR), CAST(units_value AS CHAR),
                            CAST(rate_value AS CHAR), CAST(line_value AS CHAR)));
                        SET first_date = IF(first_date IS NULL, start_value, LEAST(first_date, start_value));
                        SET last_date = IF(last_date IS NULL, end_value, GREATEST(last_date, end_value));
                        SET previous_start = start_value;
                        SET previous_end = end_value;
                        SET previous_id = read_id;
                        SET index_value = index_value + 1;
                    END WHILE;
                    SELECT COALESCE(SUM(total_amount - amount_paid), 0) INTO previous_value FROM invoices
                        WHERE subscriber_id = p_subscriber AND deleted_at IS NULL AND status NOT IN ('draft','cancelled')
                        AND total_amount > amount_paid FOR UPDATE;
                    SELECT LEAST(total_value, GREATEST(0, COALESCE(SUM(amount), 0))) INTO credit_value FROM transactions
                        WHERE subscriber_id = p_subscriber AND deleted_at IS NULL FOR UPDATE;
                    IF previous_value < 0 OR previous_value > 9999999999.99 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice amount outside storage range';
                    END IF;
                    INSERT INTO invoices (subscriber_id, meter_id, invoice_type, bill_number, bill_date, billing_period_start,
                        billing_period_end, consumption_fee, previous_balance, credit_applied, total_amount, amount_paid,
                        status, notes, created_at, updated_at)
                    VALUES (p_subscriber, p_meter, 'meter', p_number, p_date, first_date, last_date, total_value,
                        previous_value, credit_value, total_value, 0, 'issued', p_notes, p_recorded, p_recorded);
                    SET doc_id = LAST_INSERT_ID();
                    IF total_value > 0 THEN
                        INSERT INTO invoice_items (invoice_id, type, description, amount, created_at, updated_at)
                            VALUES (doc_id, 'consumption', 'استهلاك مياه وفق تفاصيل التعرفة التاريخية', total_value, p_recorded, p_recorded);
                    END IF;
                    IF previous_value > 0 THEN
                        INSERT INTO invoice_items (invoice_id, type, description, amount, created_at, updated_at)
                            VALUES (doc_id, 'previous_balance', 'متأخرات سابقة', previous_value, p_recorded, p_recorded);
                    END IF;
                    SET index_value = 0;
                    WHILE index_value < count_value DO
                        INSERT INTO invoice_tariff_lines (invoice_id, reading_id, tariff_id, tariff_name, period_start,
                            period_end, units, unit_price, amount) VALUES (doc_id,
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][0]'))),
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][1]'))),
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][2]'))),
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][3]'))),
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][4]'))),
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][5]'))),
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][6]'))),
                            JSON_UNQUOTE(JSON_EXTRACT(tariff_payload, CONCAT('$[', index_value, '][7]'))));
                        SET index_value = index_value + 1;
                    END WHILE;
                    RELEASE SAVEPOINT water_invoice_document;
                    SELECT doc_id AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.$sql);
    }

    public function issue(Invoice $expected, GatedInvoiceTransferWriter $writer, array $readingIds): Invoice
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if (! $writer->allowsIssue((int) $expected->subscriber_id, (int) $expected->meter_id)
            || $expected->bill_date->toDateString() !== $context['effective_on']) {
            throw new \DomainException('invoice_document_context_invalid');
        }
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $expected->subscriber_id, $expected->meter_id,
                $expected->bill_number, $expected->bill_date->toDateString(), $expected->notes,
                json_encode(array_map('intval', $readingIds), JSON_THROW_ON_ERROR), now()->utc()->format('Y-m-d H:i:s')]);
            $id = (int) $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        $actual = Invoice::query()->findOrFail($id);
        foreach (['subscriber_id', 'meter_id'] as $field) {
            if ((int) $actual->$field !== (int) $expected->$field) throw new \DomainException('invoice_document_result_mismatch');
        }
        foreach (['bill_date', 'billing_period_start', 'billing_period_end'] as $field) {
            if ($actual->$field->toDateString() !== $expected->$field->toDateString()) throw new \DomainException('invoice_document_result_mismatch');
        }
        foreach (['bill_number', 'invoice_type', 'status', 'notes', 'consumption_fee', 'previous_balance',
            'credit_applied', 'total_amount', 'amount_paid'] as $field) {
            if ($actual->$field !== $expected->$field) throw new \DomainException('invoice_document_result_mismatch');
        }
        // Preserve the created-event accounting effect of the original model save.
        (new PaymentService())->recalculateInvoices($actual->subscriber, $actual->meter_id);
        return $actual;
    }
}
