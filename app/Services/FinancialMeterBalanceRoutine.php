<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Meter;
use Illuminate\Support\Facades\DB;

/** Narrow definer capability: derive a meter cache from its own ledger.
 * It does not accept a balance, create ledger entries, or certify raw SQL exclusivity.
 * Install with the deployment identity, never the runtime account. */
final class FinancialMeterBalanceRoutine
{
    public const NAME = 'financial_refresh_meter_balance';

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Meter projection routine requires MySQL.');
        }
        DB::unprepared('CREATE PROCEDURE '.self::NAME.'(IN p_meter BIGINT UNSIGNED, IN p_period BIGINT UNSIGNED)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE active_scope VARCHAR(64) DEFAULT NULL;
                DECLARE open_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE locked_meter BIGINT UNSIGNED DEFAULT NULL;
                DECLARE calculated DECIMAL(65,2);
                SELECT scope_key INTO active_scope FROM financial_scopes
                    WHERE scope_key = \'water\' AND mode = \'ACTIVE\' AND active_freeze_uuid IS NULL FOR UPDATE;
                IF active_scope IS NULL THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Meter projection scope is not active\';
                END IF;
                SELECT id INTO open_period FROM financial_periods
                    WHERE id = p_period AND scope_key = \'water\' AND state = \'OPEN\'
                    AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period)
                    AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = \'approve\')
                    FOR UPDATE;
                IF open_period IS NULL THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Meter projection period is not open\';
                END IF;
                SELECT id INTO locked_meter FROM meters WHERE id = p_meter AND deleted_at IS NULL FOR UPDATE;
                IF locked_meter IS NULL THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Meter projection target missing\';
                END IF;
                SELECT COALESCE(SUM(amount), 0) INTO calculated FROM transactions
                    WHERE meter_id = p_meter AND deleted_at IS NULL FOR UPDATE;
                IF calculated < -99999999.99 OR calculated > 99999999.99 THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Meter projection exceeds storage domain\';
                END IF;
                UPDATE meters SET balance = calculated, updated_at = CURRENT_TIMESTAMP WHERE id = p_meter;
            END');
    }

    public function refresh(Meter $meter, string $expected): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?)');
        try {
            $statement->execute([(int) $meter->id, $context['period_id']]);
        } finally {
            $statement->closeCursor();
        }
        $meter->refresh();
        if ((string) $meter->balance !== $expected) {
            throw new \DomainException('financial_meter_projection_routine_mismatch');
        }
    }
}
