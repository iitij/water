<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** An event must occur in the immutable operation payload. This does not
 * authenticate a newly manufactured operation or certify source coverage. */
final class RegistryPayloadMembershipProtection
{
    private const NAME = 'fin_registry_payload_member_insert';

    private function definition(): array
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new \LogicException('Unsupported registry payload engine.');
        }
        $sqlite = $driver === 'sqlite';
        $fields = ['source_type', 'source_id', 'leg', 'currency', 'source_hash'];
        if ($sqlite) {
            $parts = array_map(static fn ($field) =>
                "json_extract(j.value, '$.{$field}') = NEW.{$field} COLLATE BINARY", $fields);
            $parts[] = "json_extract(j.value, '$.amount_minor') = CAST(NEW.amount_minor AS TEXT)";
            $match = 'EXISTS (SELECT 1 FROM json_each(o.canonical_payload, \'$.legs\') j WHERE '.implode(' AND ', $parts).')';
        } else {
            $parts = array_map(static fn ($field) => "'{$field}', NEW.{$field}", $fields);
            $parts[] = "'amount_minor', CAST(NEW.amount_minor AS CHAR)";
            $match = "JSON_CONTAINS(o.canonical_payload, JSON_OBJECT(".implode(', ', $parts)."), '$.legs') = 1";
        }
        // Only inspect an otherwise open destination. Existing period/source
        // fences retain responsibility for missing or terminal operations.
        $condition = preg_replace('/\s+/', ' ', trim("EXISTS (
            SELECT 1 FROM financial_posting_operations o
            JOIN financial_periods p ON p.id = o.period_id
            JOIN financial_scopes s ON s.scope_key = o.scope_key
            WHERE o.operation_uuid = NEW.operation_uuid AND o.scope_key = NEW.scope_key
            AND p.state = 'OPEN' AND s.active_freeze_uuid IS NULL
            AND NOT COALESCE(({$match}), 0)".($sqlite ? '' : ' FOR UPDATE').")"));
        $message = 'Financial registry event is outside operation payload';
        $body = $sqlite
            ? "WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END"
            : "BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END";
        return ["BEFORE INSERT ON financial_posting_events FOR EACH ROW {$body}", $body];
    }

    public function active(): bool
    {
        [$sql, $body] = $this->definition();
        if (DB::getDriverName() === 'sqlite') {
            $row = DB::table('sqlite_master')->where('type', 'trigger')->where('name', self::NAME)->first();
            if ($row === null) return false;
            if ($row->tbl_name !== 'financial_posting_events' || $row->sql !== 'CREATE TRIGGER '.self::NAME.' '.$sql) {
                throw new \LogicException('Unexpected registry payload membership trigger.');
            }
        } else {
            $row = FinancialTriggerMetadata::query()->where('TRIGGER_NAME', self::NAME)->first();
            if ($row === null) return false;
            if ($row->EVENT_OBJECT_TABLE !== 'financial_posting_events' || $row->EVENT_MANIPULATION !== 'INSERT'
                || $row->ACTION_TIMING !== 'BEFORE'
                || preg_replace('/\s+/', ' ', trim($row->ACTION_STATEMENT)) !== $body) {
                throw new \LogicException('Unexpected registry payload membership trigger.');
            }
        }
        return true;
    }

    public function install(): void
    {
        if (! $this->active()) DB::unprepared('CREATE TRIGGER '.self::NAME.' '.$this->definition()[0]);
        if (! $this->active()) throw new \LogicException('Registry payload membership protection incomplete.');
    }
}
