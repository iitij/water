<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Protect new receivable documents; no authority to create a debt by DML. */
final class CustodyRecoverableProtection
{
    private function definitions(): array
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) throw new \LogicException('Unsupported recoverable engine.');
        $sqlite = $driver === 'sqlite';
        $lock = $sqlite ? '' : ' FOR UPDATE';
        $defs = [];
        $add = function (string $name, string $table, string $event, string $condition, bool $scope = false) use (&$defs, $sqlite): void {
            $condition = preg_replace('/\s+/', ' ', trim($condition));
            $message = 'Custody recoverable document is immutable or fenced';
            $body = $sqlite ? "WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END"
                : ($scope ? "BEGIN DECLARE locked_scope VARCHAR(64) DEFAULT NULL; SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water' FOR UPDATE; IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END"
                    : "BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END");
            $defs[$name] = [$table, $event, "BEFORE {$event} ON {$table} FOR EACH ROW {$body}", $body];
        };
        foreach (['custody_recoverable_proposals' => 'fin_rec_prop', 'custody_recoverable_approvals' => 'fin_rec_appr'] as $table => $prefix) {
            $add($prefix.'_update', $table, 'UPDATE', '1 = 1');
            $add($prefix.'_delete', $table, 'DELETE', '1 = 1');
            $date = $table === 'custody_recoverable_proposals' ? 'NEW.proposed_on' : 'NEW.approved_on';
            $local = $sqlite ? "date(NEW.recorded_at_utc, '+3 hours')"
                : "DATE(DATE_ADD('1970-01-01 00:00:00', INTERVAL (UNIX_TIMESTAMP(NEW.recorded_at_utc) + 10800) SECOND))";
            $condition = "NOT EXISTS (SELECT 1 FROM financial_scopes s WHERE s.scope_key = 'water'
                AND s.mode = 'ACTIVE' AND s.active_freeze_uuid IS NULL AND s.currency = 'YER' AND s.timezone = 'Asia/Aden'{$lock})
                OR NOT EXISTS (SELECT 1 FROM financial_periods p WHERE p.id = NEW.period_id AND p.scope_key = 'water'
                    AND p.state = 'OPEN' AND {$date} >= p.start_on AND {$date} < p.next_on
                    AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p.id{$lock})
                    AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p.id AND j.action = 'approve'{$lock}){$lock})
                OR NOT COALESCE(({$date} = {$local}), 0)";
            if ($table === 'custody_recoverable_proposals') {
                $condition .= " OR NEW.amount_minor <= 0 OR NEW.proposed_by = NEW.collector_id
                    OR NOT EXISTS (SELECT 1 FROM cash_sessions c WHERE c.id = NEW.cash_session_id
                        AND c.user_id = NEW.collector_id{$lock})
                    OR NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.id = NEW.count_approval_id
                        AND a.event = 'cash_session.approved' AND a.entity_id = CAST(NEW.cash_session_id AS "
                        .($sqlite ? 'TEXT' : 'CHAR')."){$lock})";
                $duplicate = "EXISTS (SELECT 1 FROM {$table} d WHERE d.id = NEW.id OR d.cash_session_id = NEW.cash_session_id OR d.proposal_hash = NEW.proposal_hash)";
            } else {
                $condition .= " OR NOT EXISTS (SELECT 1 FROM custody_recoverable_proposals p WHERE p.id = NEW.proposal_id
                    AND p.period_id = NEW.period_id AND p.proposal_hash = NEW.proposal_hash
                    AND p.proposed_by <> NEW.approved_by AND p.collector_id <> NEW.approved_by
                    AND p.proposed_on <= NEW.approved_on AND p.recorded_at_utc <= NEW.recorded_at_utc{$lock})";
                $duplicate = "EXISTS (SELECT 1 FROM {$table} d WHERE d.id = NEW.id OR d.proposal_id = NEW.proposal_id)";
            }
            if ($sqlite) $condition .= " OR {$duplicate}";
            $add($prefix.'_insert', $table, 'INSERT', $condition, true);
        }
        return $defs;
    }

    private function verified(string $name, array $definition): bool
    {
        [$table, $event, $sql, $body] = $definition;
        if (DB::getDriverName() === 'sqlite') {
            $row = DB::table('sqlite_master')->where('type', 'trigger')->where('name', $name)->first();
            if (! $row) return false;
            if ($row->tbl_name !== $table || $row->sql !== "CREATE TRIGGER {$name} {$sql}") {
                throw new \LogicException('Unexpected recoverable trigger: '.$name);
            }
        } else {
            $row = FinancialTriggerMetadata::query()->where('TRIGGER_NAME', $name)->first();
            if (! $row) return false;
            if ($row->EVENT_OBJECT_TABLE !== $table || $row->EVENT_MANIPULATION !== $event
                || $row->ACTION_TIMING !== 'BEFORE'
                || preg_replace('/\s+/', ' ', trim($row->ACTION_STATEMENT)) !== $body) {
                throw new \LogicException('Unexpected recoverable trigger: '.$name);
            }
        }
        return true;
    }

    public function active(): bool
    {
        foreach ($this->definitions() as $name => $definition) {
            if (! $this->verified($name, $definition)) return false;
        }
        if (DB::getDriverName() === 'sqlite') return (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys === 1;
        foreach (['custody_recoverable_proposals' => 5, 'custody_recoverable_approvals' => 3] as $table => $count) {
            $refs = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', $table)->get();
            if ($refs->count() !== $count || $refs->contains(fn ($r) => ! in_array($r->DELETE_RULE, ['RESTRICT', 'NO ACTION'], true)
                || ! in_array($r->UPDATE_RULE, ['RESTRICT', 'NO ACTION'], true))) return false;
        }
        return true;
    }

    public function install(): void
    {
        foreach ($this->definitions() as $name => $definition) {
            if (! $this->verified($name, $definition)) DB::unprepared("CREATE TRIGGER {$name} {$definition[2]}");
        }
        if (! $this->active()) throw new \LogicException('Recoverable document protection incomplete.');
    }
}
