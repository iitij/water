<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAccountTransfer;
use App\Models\PaymentRefund;
use App\Models\Transaction;
use App\Models\TreasuryHeldCashCredit;
use Illuminate\Support\Facades\DB;

/** Restricted ledger insert: monetary values and ownership are derived from
 * persisted sources; existing ledger triggers still validate source identity.
 * An EXECUTE grant alone is not proof of business actor authorization. */
final class FinancialLedgerInsertRoutine
{
    public const NAME = 'financial_append_source_ledger';

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new \LogicException('Ledger routine requires MySQL.');
        $branches = [];
        foreach ([
            ['invoice', Invoice::class, 'invoices', 'subscriber_id', '-d.total_amount', true],
            ['invoice_reversal', Invoice::class, 'invoices', 'subscriber_id', 'd.total_amount', true],
            ['payment', Payment::class, 'payments', 'subscriber_id', 'd.amount', true],
            ['payment_reversal', Payment::class, 'payments', 'subscriber_id', '-d.amount', true],
            ['payment_transfer_in', PaymentAccountTransfer::class, 'payment_account_transfers', 'to_subscriber_id', 'd.amount', false],
            ['payment_refund', PaymentRefund::class, 'payment_refunds', 'subscriber_id', '-d.amount', false],
            ['held_cash_credit', TreasuryHeldCashCredit::class, 'treasury_held_cash_credits', 'subscriber_id', 'd.amount', false],
        ] as [$type, $class, $table, $owner, $amount, $meter]) {
            $hex = strtoupper(bin2hex($class));
            $provenance = $meter ? 'd.meter_id, d.retired_meter_id, d.retired_meter_code' : 'NULL, NULL, NULL';
            $branches[] = "WHEN BINARY p_type = BINARY '{$type}' THEN
                INSERT INTO transactions (subscriber_id, meter_id, retired_meter_id, retired_meter_code,
                    type, amount, description, reference_id, reference_type, created_at, updated_at)
                SELECT d.{$owner}, {$provenance}, '{$type}', {$amount}, p_description, d.id,
                    CONVERT(UNHEX('{$hex}') USING utf8mb4), p_recorded_at, p_recorded_at
                FROM {$table} d WHERE d.id = p_source
                    AND NOT EXISTS (SELECT 1 FROM transactions t WHERE HEX(t.reference_type) = '{$hex}'
                        AND t.reference_id = p_source AND BINARY t.type = BINARY '{$type}');";
        }
        DB::unprepared('CREATE PROCEDURE '.self::NAME."(IN p_type VARCHAR(32), IN p_source BIGINT UNSIGNED,
            IN p_description TEXT, IN p_recorded_at DATETIME, IN p_period BIGINT UNSIGNED)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE active_scope VARCHAR(64) DEFAULT NULL;
                DECLARE open_period BIGINT UNSIGNED DEFAULT NULL;
                SELECT scope_key INTO active_scope FROM financial_scopes WHERE scope_key = 'water'
                    AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                    AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                IF active_scope IS NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append scope is not active';
                END IF;
                SELECT id INTO open_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                    AND state = 'OPEN'
                    AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                    AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE)
                    FOR UPDATE;
                IF open_period IS NULL OR p_recorded_at IS NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append period or timestamp invalid';
                END IF;
                CASE ".implode(' ', $branches)."
                    ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append type unsupported';
                END CASE;
                IF ROW_COUNT() <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append source missing or already posted';
                END IF;
                SELECT LAST_INSERT_ID() AS ledger_id;
            END");
    }

    public function append(Transaction $expected): Transaction
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?)');
        try {
            $statement->execute([$expected->type, $expected->reference_id, $expected->description,
                $expected->freshTimestampString(), $context['period_id']]);
            $id = $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        $actual = $id ? Transaction::query()->find($id) : null;
        if ($actual === null || (int) $actual->subscriber_id !== (int) $expected->subscriber_id
            || (int) ($actual->meter_id ?? 0) !== (int) ($expected->meter_id ?? 0)
            || (int) ($actual->retired_meter_id ?? 0) !== (int) ($expected->retired_meter_id ?? 0)
            || $actual->retired_meter_code !== $expected->retired_meter_code
            || $actual->type !== $expected->type || $actual->reference_type !== $expected->reference_type
            || (int) $actual->reference_id !== (int) $expected->reference_id
            || (string) $actual->amount !== (string) $expected->amount
            || $actual->description !== $expected->description) {
            throw new \DomainException('financial_ledger_insert_routine_mismatch');
        }
        return $actual;
    }
}
