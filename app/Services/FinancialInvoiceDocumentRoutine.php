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
             IN p_recorded DATETIME, IN p_actor BIGINT UNSIGNED, IN p_uuid VARCHAR(36), IN p_selected LONGTEXT,
             IN p_auto_reading BIGINT UNSIGNED, IN p_permit CHAR(64), IN p_payload LONGTEXT)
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
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE version_value BIGINT UNSIGNED;
                DECLARE allocation_payload LONGTEXT;
                DECLARE allocation_revision BIGINT UNSIGNED DEFAULT NULL;
                DECLARE prior_hash CHAR(64) DEFAULT NULL;
                DECLARE invoice_value BIGINT UNSIGNED DEFAULT 0;
                DECLARE next_invoice BIGINT UNSIGNED;
                DECLARE ledger_value BIGINT UNSIGNED;
                DECLARE minor_value BIGINT;
                DECLARE ledger_bytes LONGTEXT;
                DECLARE registry_bytes LONGTEXT;
                DECLARE issue_document JSON;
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
                    IF NOT COALESCE(p_actor>0 AND REGEXP_LIKE(p_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','c')
                        AND JSON_VALID(p_selected) AND JSON_TYPE(CAST(p_selected AS JSON)) IN ('NULL','ARRAY'),0)
                        OR EXISTS (SELECT 1 FROM financial_posting_operations WHERE BINARY operation_uuid=BINARY p_uuid FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Atomic invoice issue request invalid';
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
                    -- Transitional candidate path: enforce the independent
                    -- authorization whenever supplied. Mandatory activation
                    -- awaits isolated authority delivery for automatic readings.
                    IF p_permit IS NOT NULL OR p_payload IS NOT NULL THEN
                        SELECT fence_epoch INTO epoch_value FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                        SELECT version INTO version_value FROM financial_periods WHERE id=p_period FOR UPDATE;
                        IF NOT COALESCE(REGEXP_LIKE(p_permit,'^[0-9a-f]{64}$','c')
                            AND BINARY LEFT(p_payload,CHAR_LENGTH(CONCAT('water.invoice-issue.v1',CHAR(10))))=
                                BINARY CONCAT('water.invoice-issue.v1',CHAR(10))
                            AND JSON_VALID(SUBSTRING(p_payload,CHAR_LENGTH(CONCAT('water.invoice-issue.v1',CHAR(10)))+1)),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issuance independent permit mismatch';
                        END IF;
                        SET issue_document=CAST(SUBSTRING(p_payload,CHAR_LENGTH(CONCAT('water.invoice-issue.v1',CHAR(10)))+1) AS JSON);
                        IF NOT COALESCE(JSON_LENGTH(issue_document)=19 AND JSON_CONTAINS(issue_document,JSON_OBJECT(
                            'operation','invoice_issue','scope','water','currency','YER','actor_id',p_actor,
                            'subscriber_id',p_subscriber,'meter_id',p_meter,'operation_uuid',p_uuid,'effective_on',CAST(p_date AS CHAR),
                            'notes',p_notes,'auto_reading_id',p_auto_reading,'total_minor',CAST(total_value*100 AS SIGNED),
                            'previous_minor',CAST(previous_value*100 AS SIGNED),'credit_minor',CAST(credit_value*100 AS SIGNED),
                            'period_id',p_period,'period_version',version_value,'fence_epoch',epoch_value))
                            AND BINARY CAST(JSON_EXTRACT(issue_document,'$.reading_ids') AS CHAR)=BINARY CAST(CAST(p_readings AS JSON) AS CHAR)
                            AND BINARY CAST(JSON_EXTRACT(issue_document,'$.selected_reading_ids') AS CHAR)=BINARY CAST(CAST(p_selected AS JSON) AS CHAR)
                            AND BINARY CAST(JSON_EXTRACT(issue_document,'$.tariff_lines') AS CHAR)=BINARY CAST(CAST(tariff_payload AS JSON) AS CHAR),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice issuance independent permit mismatch';
                        END IF;
                        CALL financial_consume_operation_permit(p_permit,'invoice_issue',p_actor,p_period,SHA2(p_payload,256));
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
                    CALL financial_link_invoice_observations(p_period,doc_id,'issue',p_recorded);
                    CALL financial_derive_receipt_allocation(p_subscriber,allocation_payload);
                    SELECT allocation_hash INTO prior_hash FROM payment_allocation_revisions
                        WHERE subscriber_id=p_subscriber ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                    IF prior_hash IS NULL OR BINARY prior_hash<>BINARY SHA2(allocation_payload,256) THEN
                        CALL financial_append_allocation_snapshot(p_subscriber,p_period,allocation_payload,p_recorded);
                        SELECT id INTO allocation_revision FROM payment_allocation_revisions
                            WHERE subscriber_id=p_subscriber ORDER BY revision DESC LIMIT 1 FOR UPDATE;
                    END IF;
                    invoice_loop: LOOP
                        SELECT MIN(id) INTO next_invoice FROM invoices WHERE subscriber_id=p_subscriber
                            AND deleted_at IS NULL AND status NOT IN ('draft','cancelled') AND id>invoice_value;
                        IF next_invoice IS NULL THEN LEAVE invoice_loop; END IF;
                        SET invoice_value=next_invoice;
                        CALL financial_transition_invoice(p_period,invoice_value,'allocation',NULL,NULL,p_date,p_recorded);
                        CALL financial_transition_invoice(p_period,invoice_value,'status',NULL,NULL,p_date,p_recorded);
                    END LOOP;
                    CALL financial_apply_source_ledger('invoice',doc_id,CONCAT('إصدار فاتورة رقم ',p_number),p_recorded,p_period);
                    CALL financial_refresh_meter_balance(p_meter,p_period);
                    SELECT id INTO ledger_value FROM transactions WHERE reference_id=doc_id AND HEX(reference_type)='__INVOICE_TYPE__'
                        AND type='invoice' AND deleted_at IS NULL FOR UPDATE;
                    SELECT fence_epoch INTO epoch_value FROM financial_scopes WHERE scope_key='water' FOR UPDATE;
                    SELECT version INTO version_value FROM financial_periods WHERE id=p_period FOR UPDATE;
                    SET minor_value=-total_value*100;
                    SET ledger_bytes=CONCAT('{"format":1,"transaction_id":"',ledger_value,
                        '","subscriber_id":"',p_subscriber,'","original_meter_id":"',p_meter,
                        '","posting_type":"invoice","reference_type":',JSON_QUOTE(CONVERT(UNHEX('__INVOICE_TYPE__') USING utf8mb4)),
                        ',"reference_id":"',doc_id,'","amount_minor":"',minor_value,'","currency":"YER"}');
                    SET registry_bytes=CONCAT('{"format":1,"operation_uuid":"',p_uuid,
                        '","scope":"water","period_id":',p_period,',"effective_on":"',p_date,
                        '","epoch":',epoch_value,',"version":',version_value,
                        ',"legs":[{"source_type":"ledger_transaction","source_id":"',ledger_value,
                        '","leg":"subscriber","amount_minor":"',minor_value,'","currency":"YER","source_hash":"',
                        SHA2(ledger_bytes,256),'"}]}');
                    CALL financial_record_operation(p_uuid,'water',p_period,p_date,epoch_value,version_value,
                        DATE_FORMAT(p_recorded,'%Y-%m-%dT%H:%i:%s.000000Z'),SHA2(registry_bytes,256),registry_bytes);
                    CALL financial_apply_invoice_projection(p_period,doc_id,'prove_issue',p_actor,
                        JSON_OBJECT('operation_uuid',p_uuid,'selected_reading_ids',CAST(p_selected AS JSON)),p_date,p_recorded);
                    RELEASE SAVEPOINT water_invoice_document;
                    SELECT doc_id AS atomic_invoice_id,allocation_revision AS allocation_revision;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace('__INVOICE_TYPE__',strtoupper(bin2hex(Invoice::class)),$sql));
    }

    public function issue(Invoice $expected, GatedInvoiceTransferWriter $writer, array $readingIds): Invoice
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if (! $writer->allowsIssue((int) $expected->subscriber_id, (int) $expected->meter_id)
            || $expected->bill_date->toDateString() !== $context['effective_on']) {
            throw new \DomainException('invoice_document_context_invalid');
        }
        $authority = $writer->issueContext();
        $result = null;
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $expected->subscriber_id, $expected->meter_id,
                $expected->bill_number, $expected->bill_date->toDateString(), $expected->notes,
                json_encode(array_map('intval', $readingIds), JSON_THROW_ON_ERROR), now()->utc()->format('Y-m-d H:i:s'),
                $authority['actor'], $authority['uuid'], json_encode($authority['selected'], JSON_THROW_ON_ERROR),
                $authority['auto_reading'], $authority['permit'], $authority['payload']]);
            do {
                if ($statement->columnCount()>0) {
                    foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                        if (array_key_exists('atomic_invoice_id',$row)) $result=$row;
                    }
                }
            } while ($statement->nextRowset());
            $id=(int) ($result['atomic_invoice_id'] ?? 0);
        } catch (\PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0)===1644 && in_array($error->errorInfo[2] ?? '',[
                'Invoice issuance independent permit mismatch','Financial permit missing, expired, used or mismatched',
            ],true)) throw new \DomainException('invoice_issue_independent_permit_rejected',0,$error);
            throw $error;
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
        foreach (['bill_number', 'invoice_type', 'notes', 'consumption_fee', 'previous_balance',
            'credit_applied', 'total_amount'] as $field) {
            if ($actual->$field !== $expected->$field) throw new \DomainException('invoice_document_result_mismatch');
        }
        if ((int) ($result['allocation_revision'] ?? 0)>0) {
            FinancialWriteGate::recordAllocationRevision((int) $result['allocation_revision']);
        }
        $operation=DB::table('financial_posting_operations')->where('operation_uuid',$authority['uuid'])->lockForUpdate()->sole();
        FinancialWriteGate::recordRegistryWrite($context,$authority['uuid'],$operation->payload_hash,1);
        return $actual;
    }
}
