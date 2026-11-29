<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** MySQL candidate: only insertion of a numbered source advances its sequence.
 * No runtime EXECUTE or DML grant on the sequence table is required.
 * Existing legacy rows are not rewritten. New documents in an initialized
 * scope must be numbered canonically and belong to an active open period. */
final class FinancialDocumentSequenceProtection
{
    private function definitions(): array
    {
        $definitions = [];
        foreach (['INV' => ['invoices', 'bill_number', 'bill_date'], 'REC' => ['payments', 'receipt_number', 'payment_date']] as $kind => [$table, $column, $date]) {
            // Compare ASCII sequence keys bytewise: stored-program variables
            // inherit database defaults, which can differ from table collations.
            $body = "BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE issuance_month CHAR(6);
                DECLARE proposed DECIMAL(65,0);
                DECLARE prior_number DECIMAL(65,0) DEFAULT NULL;
                DECLARE prefix VARCHAR(12);
                SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water' FOR UPDATE;
                IF locked_scope IS NOT NULL THEN
                    IF NOT EXISTS (SELECT 1 FROM financial_scopes s WHERE s.scope_key = 'water'
                        AND s.mode = 'ACTIVE' AND s.active_freeze_uuid IS NULL
                        AND s.currency = 'YER' AND s.timezone = 'Asia/Aden' AND s.calendar_version = 1 FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM financial_periods p WHERE p.scope_key = 'water'
                            AND NEW.{$date} >= p.start_on AND NEW.{$date} < p.next_on AND p.state = 'OPEN'
                            AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p.id FOR UPDATE)
                            AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p.id AND j.action = 'approve' FOR UPDATE)
                            FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document requires an open accounting period';
                    END IF;
                    IF NOT COALESCE(REGEXP_LIKE(NEW.{$column}, '^{$kind}-[1-9][0-9]{3}(0[1-9]|1[0-2])-[0-9]+
                    SET issuance_month = SUBSTRING(NEW.{$column}, 5, 6);
                    SET prefix = CONCAT('{$kind}-', issuance_month, '-');
                    IF CHAR_LENGTH(TRIM(LEADING '0' FROM SUBSTRING(NEW.{$column}, 12))) > 15 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document sequence exceeds supported range';
                    END IF;
                    SET proposed = CAST(SUBSTRING(NEW.{$column}, 12) AS DECIMAL(65,0));
                    SELECT last_number INTO prior_number FROM document_sequences WHERE kind = '{$kind}' AND BINARY period = BINARY issuance_month FOR UPDATE;
                    IF prior_number IS NULL OR prior_number = 0 THEN
                        SELECT COALESCE(MAX(CASE WHEN CHAR_LENGTH(TRIM(LEADING '0' FROM SUBSTRING({$column}, 12))) > 15
                            THEN 999999999999999 ELSE CAST(SUBSTRING({$column}, 12) AS DECIMAL(65,0)) END), 0)
                            INTO prior_number FROM {$table}
                            WHERE BINARY UPPER(LEFT({$column}, 11)) = BINARY prefix
                            AND REGEXP_LIKE(SUBSTRING({$column}, 12), '^[0-9]+$', 'c');
                    END IF;
                    IF proposed <> prior_number + 1 OR proposed > 999999999999999
                        OR BINARY NEW.{$column} <> BINARY CONCAT(prefix, LPAD(CAST(proposed AS CHAR), GREATEST(4, CHAR_LENGTH(CAST(proposed AS CHAR))), '0')) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document sequence does not match next number';
                    END IF;
                    INSERT INTO document_sequences (kind, period, last_number) VALUES ('{$kind}', issuance_month, proposed)
                        ON DUPLICATE KEY UPDATE last_number = proposed;
                END IF;
            END";
            $definitions['fin_sequence_'.$table.'_insert'] = [$table, preg_replace('/\s+/', ' ', trim($body))];
        }
        return $definitions;
    }

    public function active(): bool
    {
        if (DB::getDriverName() !== 'mysql') return false;
        $rows = FinancialTriggerMetadata::query();
        foreach ($this->definitions() as $name => [$table, $body]) {
            $row = $rows->where('TRIGGER_NAME', $name)->first();
            if ($row === null || $row->EVENT_OBJECT_TABLE !== $table || $row->EVENT_MANIPULATION !== 'INSERT'
                || $row->ACTION_TIMING !== 'BEFORE'
                || preg_replace('/\s+/', ' ', trim($row->ACTION_STATEMENT)) !== $body) return false;
        }
        return true;
    }

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new \LogicException('Document sequence protection requires MySQL.');
        if ($this->active()) return;
        foreach ($this->definitions() as $name => [$table, $body]) {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE INSERT ON {$table} FOR EACH ROW {$body}");
        }
        if (! $this->active()) throw new \LogicException('Document sequence protection incomplete.');
    }
}
, 'c'), 0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document number must be canonical';
                    END IF;
                    SET issuance_month = SUBSTRING(NEW.{$column}, 5, 6);
                    SET prefix = CONCAT('{$kind}-', issuance_month, '-');
                    IF CHAR_LENGTH(TRIM(LEADING '0' FROM SUBSTRING(NEW.{$column}, 12))) > 15 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document sequence exceeds supported range';
                    END IF;
                    SET proposed = CAST(SUBSTRING(NEW.{$column}, 12) AS DECIMAL(65,0));
                    SELECT last_number INTO prior_number FROM document_sequences WHERE kind = '{$kind}' AND BINARY period = BINARY issuance_month FOR UPDATE;
                    IF prior_number IS NULL OR prior_number = 0 THEN
                        SELECT COALESCE(MAX(CASE WHEN CHAR_LENGTH(TRIM(LEADING '0' FROM SUBSTRING({$column}, 12))) > 15
                            THEN 999999999999999 ELSE CAST(SUBSTRING({$column}, 12) AS DECIMAL(65,0)) END), 0)
                            INTO prior_number FROM {$table}
                            WHERE BINARY UPPER(LEFT({$column}, 11)) = BINARY prefix
                            AND REGEXP_LIKE(SUBSTRING({$column}, 12), '^[0-9]+$', 'c');
                    END IF;
                    IF proposed <> prior_number + 1 OR proposed > 999999999999999
                        OR BINARY NEW.{$column} <> BINARY CONCAT(prefix, LPAD(CAST(proposed AS CHAR), GREATEST(4, CHAR_LENGTH(CAST(proposed AS CHAR))), '0')) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document sequence does not match next number';
                    END IF;
                    INSERT INTO document_sequences (kind, period, last_number) VALUES ('{$kind}', issuance_month, proposed)
                        ON DUPLICATE KEY UPDATE last_number = proposed;
                END IF;
            END";
            $definitions['fin_sequence_'.$table.'_insert'] = [$table, preg_replace('/\s+/', ' ', trim($body))];
        }
        return $definitions;
    }

    public function active(): bool
    {
        if (DB::getDriverName() !== 'mysql') return false;
        $rows = FinancialTriggerMetadata::query();
        foreach ($this->definitions() as $name => [$table, $body]) {
            $row = $rows->where('TRIGGER_NAME', $name)->first();
            if ($row === null || $row->EVENT_OBJECT_TABLE !== $table || $row->EVENT_MANIPULATION !== 'INSERT'
                || $row->ACTION_TIMING !== 'BEFORE'
                || preg_replace('/\s+/', ' ', trim($row->ACTION_STATEMENT)) !== $body) return false;
        }
        return true;
    }

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new \LogicException('Document sequence protection requires MySQL.');
        if ($this->active()) return;
        foreach ($this->definitions() as $name => [$table, $body]) {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE INSERT ON {$table} FOR EACH ROW {$body}");
        }
        if (! $this->active()) throw new \LogicException('Document sequence protection incomplete.');
    }
}
