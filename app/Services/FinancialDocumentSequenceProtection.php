<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** MySQL candidate: only insertion of a numbered source advances its sequence.
 * No runtime EXECUTE or DML grant on the sequence table is required.
 * Noncanonical legacy numbers are not adopted or rewritten here. */
final class FinancialDocumentSequenceProtection
{
    private function definitions(): array
    {
        $definitions = [];
        foreach (['INV' => ['invoices', 'bill_number'], 'REC' => ['payments', 'receipt_number']] as $kind => [$table, $column]) {
            // Compare ASCII sequence keys bytewise: stored-program variables
            // inherit database defaults, which can differ from table collations.
            $body = "BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE issuance_month CHAR(6);
                DECLARE proposed DECIMAL(65,0);
                DECLARE prior_number DECIMAL(65,0) DEFAULT NULL;
                DECLARE prefix VARCHAR(12);
                IF REGEXP_LIKE(NEW.{$column}, '^{$kind}-[1-9][0-9]{3}(0[1-9]|1[0-2])-[0-9]+$', 'c') THEN
                    SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water' FOR UPDATE;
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
