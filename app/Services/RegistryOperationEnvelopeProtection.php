<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Reject malformed operation envelopes before they become immutable.
 * A consistent envelope is not evidence of authorized financial effects. */
final class RegistryOperationEnvelopeProtection
{
    private const NAME = 'fin_registry_envelope_insert';

    private function definition(): array
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new \LogicException('Unsupported registry envelope engine.');
        }
        $sqlite = $driver === 'sqlite';
        $payload = 'NEW.canonical_payload';
        $checks = [];
        foreach (['operation_uuid' => 'operation_uuid', 'scope' => 'scope_key',
            'effective_on' => 'effective_on'] as $field => $column) {
            $extract = "JSON_EXTRACT({$payload}, '$.{$field}')";
            $checks[] = $sqlite
                ? "JSON_TYPE({$payload}, '$.{$field}') = 'text' AND {$extract} = NEW.{$column} COLLATE BINARY"
                : "JSON_TYPE({$extract}) = 'STRING' AND BINARY JSON_UNQUOTE({$extract}) = BINARY NEW.{$column}";
        }
        foreach (['format' => '1', 'period_id' => 'NEW.period_id',
            'epoch' => 'NEW.fence_epoch', 'version' => 'NEW.period_version'] as $field => $value) {
            $extract = "JSON_EXTRACT({$payload}, '$.{$field}')";
            $checks[] = $sqlite
                ? "JSON_TYPE({$payload}, '$.{$field}') = 'integer' AND {$extract} = {$value}"
                : "JSON_TYPE({$extract}) IN ('INTEGER', 'UNSIGNED INTEGER') AND JSON_UNQUOTE({$extract}) = CAST({$value} AS CHAR)";
        }
        $checks[] = $sqlite
            ? "JSON_TYPE({$payload}, '$.legs') = 'array' AND JSON_ARRAY_LENGTH({$payload}, '$.legs') BETWEEN 1 AND 10000"
            : "JSON_TYPE(JSON_EXTRACT({$payload}, '$.legs')) = 'ARRAY' AND JSON_LENGTH({$payload}, '$.legs') BETWEEN 1 AND 10000";
        // SQLite has no built-in SHA-256. Its PHP registry verification
        // independently checks the exact bytes and digest.
        if (! $sqlite) $checks[] = "BINARY NEW.payload_hash = BINARY SHA2({$payload}, 256)";
        $valid = implode(') AND (', $checks);
        $invalid = "CASE WHEN JSON_VALID({$payload}) = 1 THEN NOT COALESCE((({$valid})), 0) ELSE 1 END";
        $condition = preg_replace('/\s+/', ' ', trim($invalid));
        // Keep the same rejection message as the existing period fence so
        // simultaneous violations do not depend on trigger execution order.
        $message = 'Financial registry evidence is immutable or fenced';
        $body = $sqlite
            ? "WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END"
            : "BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END";
        return ["BEFORE INSERT ON financial_posting_operations FOR EACH ROW {$body}", $body];
    }

    public function active(): bool
    {
        [$sql, $body] = $this->definition();
        if (DB::getDriverName() === 'sqlite') {
            $row = DB::table('sqlite_master')->where('type', 'trigger')->where('name', self::NAME)->first();
            if ($row === null) return false;
            if ($row->tbl_name !== 'financial_posting_operations' || $row->sql !== 'CREATE TRIGGER '.self::NAME.' '.$sql) {
                throw new \LogicException('Unexpected registry envelope trigger.');
            }
        } else {
            $row = FinancialTriggerMetadata::query()->where('TRIGGER_NAME', self::NAME)->first();
            if ($row === null) return false;
            if ($row->EVENT_OBJECT_TABLE !== 'financial_posting_operations' || $row->EVENT_MANIPULATION !== 'INSERT'
                || $row->ACTION_TIMING !== 'BEFORE'
                || preg_replace('/\s+/', ' ', trim($row->ACTION_STATEMENT)) !== $body) {
                throw new \LogicException('Unexpected registry envelope trigger.');
            }
        }
        return true;
    }

    public function install(): void
    {
        if (! $this->active()) DB::unprepared('CREATE TRIGGER '.self::NAME.' '.$this->definition()[0]);
        if (! $this->active()) throw new \LogicException('Registry envelope protection incomplete.');
    }
}
