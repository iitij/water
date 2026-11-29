<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;

/** Narrow definer capability: derive the subscriber-level cache from ledger rows without a meter.
 * It does not accept a balance, create ledger entries, or certify raw SQL exclusivity.
 * Install with the deployment identity, never the runtime account. */
final class FinancialSubscriberBalanceRoutine
{
    public const NAME = 'financial_refresh_subscriber_balance';

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Subscriber projection routine requires MySQL.');
        }
        DB::unprepared('CREATE PROCEDURE '.self::NAME.'(IN p_subscriber BIGINT UNSIGNED, IN p_period BIGINT UNSIGNED)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE active_scope VARCHAR(64) DEFAULT NULL;
                DECLARE open_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE locked_subscriber BIGINT UNSIGNED DEFAULT NULL;
                DECLARE calculated DECIMAL(65,2);
                SELECT scope_key INTO active_scope FROM financial_scopes
                    WHERE scope_key = \'water\' AND mode = \'ACTIVE\' AND active_freeze_uuid IS NULL FOR UPDATE;
                IF active_scope IS NULL THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Subscriber projection scope is not active\';
                END IF;
                SELECT id INTO open_period FROM financial_periods
                    WHERE id = p_period AND scope_key = \'water\' AND state = \'OPEN\'
                    AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period)
                    AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = \'approve\')
                    FOR UPDATE;
                IF open_period IS NULL THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Subscriber projection period is not open\';
                END IF;
                SELECT id INTO locked_subscriber FROM subscribers WHERE id = p_subscriber AND deleted_at IS NULL FOR UPDATE;
                IF locked_subscriber IS NULL THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Subscriber projection target missing\';
                END IF;
                SELECT COALESCE(SUM(amount), 0) INTO calculated FROM transactions
                    WHERE subscriber_id = p_subscriber AND meter_id IS NULL AND deleted_at IS NULL FOR UPDATE;
                IF calculated < -9999999999.99 OR calculated > 9999999999.99 THEN
                    SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Subscriber projection exceeds storage domain\';
                END IF;
                UPDATE subscribers SET balance = calculated, updated_at = CURRENT_TIMESTAMP WHERE id = p_subscriber;
            END');
    }

    public function refresh(Subscriber $subscriber, string $expected): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?)');
        try {
            $statement->execute([(int) $subscriber->id, $context['period_id']]);
        } finally {
            $statement->closeCursor();
        }
        $subscriber->refresh();
        if ((string) $subscriber->balance !== $expected) {
            throw new \DomainException('financial_subscriber_projection_routine_mismatch');
        }
    }
}
